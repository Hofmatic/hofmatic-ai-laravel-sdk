<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Hofmatic\AI\Client;
use Hofmatic\AI\Data\Task;
use Hofmatic\AI\Exceptions\ProtocolException;
use Hofmatic\AI\Registration\RegistrationManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/** Laravel conversations. External ids and prior messages never come from the browser. */
final class ApiChat implements ChatDriver
{
    public function __construct(private Client $client, private InteractiveChat $interactive) {}

    public function handle(Authenticatable $user, ChatPermissions $access, array $command): array
    {
        abort_unless($access->allows('chat') && $user->getAuthIdentifier() !== null, 403);
        abort_unless(in_array($command['action'], ['open', 'send', 'refresh', 'cancel', 'resume', 'steer', 'decide'], true), 422);
        abort_if(! empty($command['files']) && (! $access->allows('upload') || ! $access->allows('decide')), 403);
        $manager = app(RegistrationManager::class);
        $scope = $manager->managed()
            ? [rtrim((string) config('hofmatic-ai.url'), '/'), $manager->identity(), config('hofmatic-ai.chat_guard')]
            : [config('hofmatic-ai.url'), config('hofmatic-ai.key'), config('hofmatic-ai.chat_guard'),
                config('hofmatic-ai.connection_id'), config('hofmatic-ai.organization_ref')];
        $key = 'hofmatic:chat:'.hash('sha256', json_encode([
            ...$scope,
            $user::class, $user->getAuthIdentifier(), $access->workspace(),
        ], JSON_THROW_ON_ERROR));

        return Cache::lock($key.':lock', 180)->block(2, function () use ($key, $command, $user, $access) {
            $data = Cache::get($key);
            $index = $data ? Crypt::decrypt($data) : [];
            $action = $command['action'];
            $id = $command['id'] ?? null;
            $thread = null;
            if ($id !== null) {
                abort_unless(isset($index[$id]) && ($stored = Cache::get($key.':'.$id)), 404);
                $thread = Crypt::decrypt($stored);
            }
            if ($action === 'send' && ! $thread) {
                // A retry of the first message must select the same conversation.
                $id = $command['request_id'];
                $stored = Cache::get($key.':'.$id);
                $thread = $stored ? Crypt::decrypt($stored) : [
                    'id' => $id, 'title' => Str::limit($command['message'], 72), 'messages' => [],
                    'conversation' => null, 'status' => 'new', 'files' => [], 'subject' => 'sdk-chat-'.hash('sha256', $key.$id),
                    'revision' => 0, 'actions' => [],
                ];
            }
            if (! $thread) {
                abort_unless($action === 'open', 404);
            } elseif ($action !== 'open') {
                $reference = 'sdk-turn-'.hash('sha256', $key.$id.$action.($command['request_id'] ?? ''));
                $attachments = $action === 'send' ? AttachmentTool::store($thread['subject'], $command['files'] ?? []) : [];
                $fingerprint = hash('sha256', json_encode([$command['message'] ?? '', array_keys($attachments)], JSON_THROW_ON_ERROR));
                if ($action === 'send' && ($thread['reference'] ?? '') === $reference) {
                    abort_unless($thread['instruction'] === $fingerprint, 409);
                } elseif ($action === 'send') {
                    abort_unless(in_array($thread['status'], ['new', 'completed', 'failed', 'cancelled'], true)
                        && $thread['revision'] === ($command['revision'] ?? 0), 409);
                    $thread['files'] = $attachments + $thread['files'];
                    if (! $access->allows('upload')) {
                        $thread['files'] = [];
                    }
                    unset($thread['decision'], $thread['review'], $thread['local'], $thread['binding']);
                    $task = $this->interactive->start($user, $access, $thread, $reference, $command['message']);
                    $thread['reference'] = $reference;
                    $thread['instruction'] = $fingerprint;
                    $thread['task'] = $task->id;
                    $thread['revision']++;
                    $thread['messages'][] = ['role' => 'user', 'text' => $command['message'], 'files' => array_column($attachments, 'name')];
                    $thread['updated_at'] = now()->toAtomString();
                    $this->observe($thread, $task, $user);
                    if ($thread['interactive']) {
                        ChatBinding::bind($user, $access, $thread);
                        if (in_array($task->status, ['waiting_for_input', 'waiting_for_review'], true)) {
                            $this->observe($thread, $this->interactive->step($user, $access, $thread, ['action' => 'refresh'], $reference), $user);
                        }
                    }
                } elseif (! empty($thread['interactive']) && ! in_array($thread['status'], ['completed', 'failed', 'cancelled'], true)) {
                    $this->observe($thread, $this->interactive->step($user, $access, $thread, $command, $reference), $user);
                } elseif ($action !== 'send' && ! in_array($thread['status'], ['completed', 'failed', 'cancelled'], true)) {
                    if ($action !== 'refresh') {
                        abort_unless(($command['revision'] ?? null) === $thread['revision']
                            && in_array($action, $thread['actions'], true), 409);
                    }
                    $task = match ($action) {
                        'cancel' => $this->client->cancelTask($thread['task'], $reference),
                        'resume' => $this->client->resumeTask($thread['task'], $reference),
                        default => $this->client->task($thread['task']),
                    };
                    $this->observe($thread, $task, $user);
                }
                $index[$id] = ['id' => $id, 'title' => $thread['title'], 'updated_at' => $thread['updated_at']];
                $expires = now()->addDays((int) config('hofmatic-ai.chat_history_days', 30));
                Cache::put($key.':'.$id, Crypt::encrypt($thread), $expires);
                $index[$id]['expires'] = $expires->timestamp;
                $index = array_filter($index, fn ($item) => $item['expires'] > time());
                Cache::put($key, Crypt::encrypt($index), $expires);
            }

            return [
                'permissions' => ['upload' => $access->allows('decide') && (! $thread || ! in_array('steer', $thread['actions'], true)
                    || isset($thread['tools'][AttachmentTool::NAME]))],
                'history' => collect($index)->where('expires', '>', time())->sortByDesc('updated_at')->values()->all(),
                'thread' => $thread ? array_intersect_key($thread, array_flip([
                    'id', 'revision', 'messages', 'title', 'status', 'actions', ...($access->allows('decide') ? ['decision'] : []),
                ])) : null,
            ];
        });
    }

    private function observe(array &$thread, Task $task, Authenticatable $user): void
    {
        if ($task->reference !== $thread['reference'] || $task->subjectRef !== $thread['subject']
            || $task->id !== $thread['task'] || ! $task->conversationId
            || ($thread['conversation'] !== null && $thread['conversation'] !== $task->conversationId)) {
            throw new ProtocolException('Unexpected chat task.');
        }
        $thread['conversation'] = $task->conversationId;
        $thread['status'] = $task->status;
        $thread['actions'] = array_values(array_intersect($task->actions, ['cancel', 'resume', 'steer']));
        if ($task->status === 'completed') {
            $result = $this->client->result($task->resultId ?? throw new ProtocolException('Missing result.'),
                $thread['interactive'] ? PersonalChannel::proof($user, 'read_result', $task->resultId) : null);
            $message = $result->output['message'] ?? null;
            if ($result->id !== $task->resultId || $result->taskId !== $task->id || ! is_string($message) || trim($message) === '') {
                throw new ProtocolException('Unexpected chat result.');
            }
            $thread['messages'][] = ['role' => 'assistant', 'text' => $message];
            $thread['updated_at'] = now()->toAtomString();
        }
    }
}
