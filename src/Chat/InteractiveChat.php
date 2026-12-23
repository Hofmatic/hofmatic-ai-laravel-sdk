<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Hofmatic\AI\Client;
use Hofmatic\AI\Data\ApprovalRequest;
use Hofmatic\AI\Data\Task;
use Hofmatic\AI\Data\TaskRequest;
use Hofmatic\AI\Data\TaskSnapshot;
use Hofmatic\AI\Models\ModelRegistry;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

final readonly class InteractiveChat
{
    public function __construct(private Client $client, private PersonalChannel $channel, private ModelRegistry $models,
        private ToolRegistry $registry, private ChatProposals $proposals) {}

    public function start(Authenticatable $actor, ChatPermissions $access, array &$thread, string $key, string $message): Task
    {
        $catalog = $access->allows('decide') ? $this->registry->definitions($actor) : [];
        $thread['models'] = $access->allows('decide') ? $this->models->operations($actor) : [];
        $thread['tools'] = $thread['effects'] = [];
        $reads = $actions = [];
        foreach ($catalog as $name => $definition) {
            $thread['tools'][$name] = $definition->version;
            if ($definition->effect === 'read') {
                $reads[$name] = $definition;
            } elseif (in_array($definition->effect, ['proposal', 'write'], true)) {
                $thread['effects'][$name] = $definition->effect;
                $actions[] = $definition->toArray();
            } else {
                abort(422, 'Onbekend tooleffect.');
            }
        }
        $thread['interactive'] = (bool) ($catalog || $thread['models']);
        if (! $thread['interactive']) {
            abort_if(! empty($thread['files']), 403);

            return $this->client->startTask(new TaskRequest($key, $message, $thread['subject'], $thread['conversation']), $key);
        }
        foreach (['organization_ref', 'issuer', 'instance_id', 'environment', 'connection_id', 'approval_private_key'] as $setting) {
            abort_unless(filled(config('hofmatic-ai.'.$setting)), 503, 'De persoonlijke HofmaticAI-koppeling is niet ingesteld.');
        }
        abort_if($reads && blank(config('hofmatic-ai.worker_key')), 503, 'Stel de HofmaticAI-worker in.');
        $instructions = 'Beantwoord de gebruiker in diens taal. '.$this->models->proposalInstructions($thread['models']);
        if ($actions) {
            $instructions .= "\nOffer one local action using propose with proposal.tool and proposal.arguments. Only the user can authorize execution. Actions: "
                .json_encode($actions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $scope = hash('sha256', json_encode([config('hofmatic-ai.url'), config('hofmatic-ai.connection_id'),
            config('hofmatic-ai.organization_ref'), $access->workspace()], JSON_THROW_ON_ERROR));
        [$agent, $set, $version] = $this->channel->register($scope, ['name' => config('hofmatic-ai.chat_name'),
            'instructions' => $instructions, 'tools' => array_keys($reads)], $reads, config('hofmatic-ai.chat_name'));
        $thread['source'] = ['module_ref' => 'chat-'.$thread['id'], 'source_ref' => $thread['subject'], 'source_version' => $version];
        $instruction = AttachmentTool::instruction($message, $thread['files']);
        if (mb_strlen($instruction) > 16000) {
            throw ValidationException::withMessages(['message' => 'Kort je bericht in of stuur minder bijlagen tegelijk.']);
        }

        return $this->client->startTask(new TaskRequest($key, $instruction, $thread['subject'], $thread['conversation'],
            agentId: $agent, toolsetId: $set, tools: array_keys($reads), context: [
                'interactive' => true, 'organization_ref' => (string) config('hofmatic-ai.organization_ref'),
                'reviewer_ref' => (string) $actor->getAuthIdentifier(), ...$thread['source'],
                'source_label' => config('hofmatic-ai.chat_name'),
            ]), $key);
    }

    public function step(Authenticatable $actor, ChatPermissions $access, array &$thread, array $command, string $key): Task
    {
        $action = $command['action'];
        $id = $thread['task'];
        $snapshot = $this->channel->snapshot($actor, $id, $thread['reference'], $thread['subject']);
        $task = $snapshot->task;
        abort_unless($thread['conversation'] === $task->conversationId, 409);
        $progress = $snapshot->progress ?? $this->client->progress($id, PersonalChannel::proof($actor, 'read_progress', $id));
        $changed = $progress['binding'] !== ($thread['binding'] ?? null);
        if ($action !== 'refresh') {
            abort_unless($command['revision'] === $thread['revision'], 409);
            if ($action === 'decide') {
                abort_if($changed || ! $access->allows('decide') || ! empty($command['selection'])
                    || ! in_array($command['decision'], array_column($thread['decision']['choices'] ?? [], 'id'), true), 409);
                $choice = $command['decision'];
                if (isset($thread['local'])) {
                    $receipt = $this->proposals->resolve($actor, $access, $thread, $choice);
                    $task = $this->channel->control($actor, $id, 'steer', $progress, $key,
                        $choice === 'deny' ? 'Voorstel afgewezen.' : 'Voorstel goedgekeurd. Controleer het resultaat.', $receipt);
                    $thread['messages'][] = ['role' => 'user', 'text' => $choice === 'deny' ? 'Voorstel afgewezen' : 'Voorstel goedgekeurd'];
                } else {
                    $review = $thread['review'] ?? abort(409);
                    $this->approve($actor, $thread, $snapshot, $review, $choice, $key);
                    $thread['messages'][] = ['role' => 'user', 'text' => $choice === 'deny' ? 'Geweigerd' : 'Eenmalig toegestaan'];
                    $task = $this->client->task($id);
                }
            } else {
                abort_unless(in_array($action, $task->actions, true), 409);
                $message = null;
                if ($action === 'steer') {
                    abort_if(! empty($command['files']) && ! isset($thread['tools'][AttachmentTool::NAME]), 403);
                    $new = AttachmentTool::store($thread['subject'], $command['files'] ?? []);
                    $thread['files'] = $new + $thread['files'];
                    $message = AttachmentTool::instruction($command['message'], $new);
                    abort_if(mb_strlen($message) > 3000, 422);
                    ChatBinding::bind($actor, $access, $thread);
                    $thread['messages'][] = ['role' => 'user', 'text' => $command['message'], 'files' => array_column($new, 'name')];
                }
                $task = $this->channel->control($actor, $id, $action, $progress, $key, $message);
            }
            unset($thread['review'], $thread['decision'], $thread['local'], $thread['binding']);
            $thread['revision']++;
            if (in_array($task->status, ['waiting_for_review', 'waiting_for_input'], true)) {
                return $this->step($actor, $access, $thread, ['action' => 'refresh'], $key);
            }

            return $task;
        }
        if ($changed) {
            unset($thread['review'], $thread['decision'], $thread['local']);
            $thread['binding'] = $progress['binding'];
            $thread['revision']++;
        }
        if ($task->status === 'waiting_for_tool') {
            app(Worker::class)->whenIdle($id, fn () => app(Worker::class)->runReady($snapshot));
        }
        if ($task->status === 'waiting_for_review') {
            $request = $this->review($actor, $thread, $snapshot, $progress);
            $choices = array_values(array_intersect($request->choices, ['allow_once', 'deny']));
            $thread['review'] = ['id' => $request->id, 'binding' => $request->binding, 'operation' => $request->operation, 'choices' => $choices];
            $arguments = $progress['tool']['arguments'];
            if ($request->operation === AttachmentTool::NAME) {
                $arguments['document'] = $thread['files'][$arguments['document'] ?? '']['name'] ?? abort(409);
            }
            $definition = $this->registry->visible($actor, $request->operation) ?? abort(403);
            $thread['decision'] = ['label' => $definition->description, 'detail' => ChatProposals::describe($arguments),
                'choices' => array_map(fn ($choice) => ['id' => $choice, 'label' => $choice === 'deny' ? 'Weigeren' : 'Eenmalig toestaan'], $choices)];
        }
        if ($changed && $task->status === 'waiting_for_input') {
            $prompt = $progress['prompt'];
            $thread['messages'][] = ['role' => 'assistant', 'text' => $prompt['message']];
            if (isset($prompt['proposal'])) {
                $this->proposals->preview($actor, $access, $thread, $prompt['proposal']);
            }
        }

        return $task;
    }

    private function review(Authenticatable $actor, array $thread, TaskSnapshot $snapshot, array $progress): ApprovalRequest
    {
        $task = $thread['task'];
        $items = $snapshot->approvals ?? $this->client->approvals(PersonalChannel::proof($actor, 'read_approvals', $task), ['task_id' => $task]);
        $pending = array_values(array_filter($items, fn ($item) => in_array($item->status, ['pending', 'awaiting_confirmation'], true)));
        abort_unless(count($pending) === 1, 409);
        $request = $pending[0];
        $source = $thread['source'];
        abort_unless($request->taskId === $task && $request->operation === ($progress['tool']['name'] ?? null)
            && $request->moduleRef === $source['module_ref'] && $request->sourceRef === $source['source_ref']
            && $request->sourceVersion === $source['source_version'] && $request->expiresAt->getTimestamp() > time()
            && isset($thread['tools'][$request->operation]) && ! isset($thread['effects'][$request->operation]), 409);

        return $request;
    }

    private function approve(Authenticatable $actor, array $thread, TaskSnapshot $snapshot, array $review, string $choice, string $key): void
    {
        $progress = $snapshot->progress ?? $this->client->progress($thread['task'], PersonalChannel::proof($actor, 'read_progress', $thread['task']));
        $request = $this->review($actor, $thread, $snapshot, $progress);
        $definition = $this->registry->visible($actor, $request->operation) ?? abort(403);
        abort_unless($definition->version === $thread['tools'][$request->operation] && $definition->effect === 'read', 403);
        $ready = $this->channel->decide($actor, $thread['task'], $review, $request, $choice, $key, $snapshot);
        if ($ready) {
            app(Worker::class)->whenIdle($thread['task'], fn () => app(Worker::class)->runReady($ready));
        }
    }
}
