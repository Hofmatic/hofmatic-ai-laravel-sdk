<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use DateTimeImmutable;
use Hofmatic\AI\Chat\ChatBinding;
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\Fields;
use Hofmatic\AI\Data\TaskSnapshot;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Worker
{
    public function __construct(private readonly Client $client, private readonly ToolRegistry $registry) {}

    /** Wake a released read only after the caller has persisted its local decision. */
    public function dispatchReady(TaskSnapshot $snapshot): void
    {
        DB::afterCommit(function () use ($snapshot): void {
            $run = function () use ($snapshot): void {
                try {
                    $this->whenIdle($snapshot->task->id, fn () => $this->runReady($snapshot));
                } catch (\Throwable $error) {
                    // The remote call remains recoverable. A transport failure here
                    // must not turn a recorded decision into another user action.
                    report($error);
                }
            };
            if (app()->runningInConsole()) {
                $run();
            } else {
                app()->terminating($run);
            }
        });
    }

    /** Coalesce recovery with an immediate delivery. Never lock the user interface.
     * The remote worker claim remains authoritative even if this cache is lost. */
    public function whenIdle(string $taskId, \Closure $synchronize): void
    {
        Cache::lock('hofmatic-ai:delivery:'.hash('sha256', $taskId), 300)->get($synchronize);
    }

    /** The task client cannot claim work. Use the worker's own key and exact step. */
    public function runReady(TaskSnapshot $snapshot): int
    {
        $task = $snapshot->task;
        if ($snapshot->progress === null) {
            return $this->runOnce($task->id, 1);
        }
        if ($task->status !== 'waiting_for_tool' || $task->step === null) {
            throw new ProtocolException('A current task step is required.');
        }
        try {
            $assignment = $this->client->post('tool-calls/'.Client::segment($task->id).'/claim-next',
                ['step' => $task->step], 'claim-'.Str::uuid());
        } catch (ApiException $error) {
            if (in_array($error->status, [404, 409, 410], true)) {
                return 0;
            }
            throw $error;
        }
        $call = ToolCall::fromArray($assignment);
        if (($assignment['status'] ?? null) !== 'claimed' || $call->taskId !== $task->id
            || $call->subjectRef !== $task->subjectRef || $call->reference !== $task->reference
            || $call->conversationId !== $task->conversationId) {
            throw new ProtocolException('The tool assignment does not match the requested task.');
        }
        try {
            return (int) $this->process('tool-calls/'.Client::segment($call->id), $call, freshClaim: true);
        } catch (ToolSuperseded) {
            return 0;
        }
    }

    public function runOnce(?string $taskId = null, int $limit = 10): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('A worker pass accepts between 1 and 100 tool calls.');
        }

        $query = ['limit' => $limit];
        if ($taskId !== null) {
            $query['task_id'] = $taskId;
        }

        $calls = $this->client->get('tool-calls', $query);
        $completed = 0;
        foreach (array_slice($calls, 0, $limit) as $pending) {
            if (($pending['status'] ?? null) !== 'pending') {
                continue;
            }

            if ($taskId !== null && Fields::text($pending, 'task_id') !== $taskId) {
                throw new ProtocolException('The tool call does not belong to the requested task.');
            }

            $id = Fields::text($pending, 'id');
            $path = 'tool-calls/'.Client::segment($id);
            try {
                $assignment = $this->client->post($path.'/claim', [], 'claim-'.Str::uuid());
            } catch (ApiException $error) {
                if (in_array($error->status, [404, 409, 410], true)) {
                    continue;
                }

                throw $error;
            }

            $call = ToolCall::fromArray($assignment);
            if (($assignment['status'] ?? null) !== 'claimed' || $call->id !== $id
                || $call->taskId !== Fields::text($pending, 'task_id')) {
                throw new ProtocolException('The tool assignment does not match the requested call.');
            }

            try {
                if ($this->process($path, $call)) {
                    $completed++;
                }
            } catch (ToolSuperseded) {
                continue;
            }
        }

        return $completed;
    }

    private function process(string $path, ToolCall $call, bool $freshClaim = false): bool
    {
        if ($call->expiresAt <= new DateTimeImmutable || (! $freshClaim && ! $this->isCurrent($path, $call))) {
            return false;
        }

        $tool = $this->registry->find($call->name, $call->version);
        $outcome = ['error' => 'tool_unavailable'];
        if ($tool !== null && (! ChatBinding::owns($call) || $tool->definition()->effect === 'read')) {
            $outcome = ['error' => 'tool_forbidden'];
            if ((! ChatBinding::owns($call) || ChatBinding::actor($call)) && $tool->authorize($call) && $call->expiresAt > new DateTimeImmutable) {
                try {
                    $result = $tool->execute($call);
                    if ($result !== [] && array_is_list($result)) {
                        throw new ToolRejected;
                    }

                    $outcome = ['result' => (object) $result];
                } catch (ToolRejected) {
                    $outcome = ['error' => 'tool_rejected'];
                }
            }
        }

        if (! $this->isCurrent($path, $call)) {
            return false;
        }

        if (isset($outcome['result']) && ((ChatBinding::owns($call) && ! ChatBinding::actor($call)) || ! $tool->authorize($call)
            || ($tool instanceof VerifiesReadResult && ! $tool->stillVisible($call, (array) $outcome['result'])))) {
            $outcome = ['error' => 'tool_forbidden'];
        }

        if ($call->expiresAt <= new DateTimeImmutable) {
            return false;
        }

        try {
            $this->client->post($path.'/complete', ['claim_id' => $call->claimId] + $outcome, 'complete-'.$call->claimId);
        } catch (ApiException $error) {
            if (in_array($error->status, [404, 409, 410], true)) {
                return false;
            }

            throw $error;
        }

        return true;
    }

    private function isCurrent(string $path, ToolCall $call): bool
    {
        if ($call->expiresAt <= new DateTimeImmutable) {
            return false;
        }

        try {
            $current = $this->client->get($path);
        } catch (ApiException $error) {
            if (in_array($error->status, [403, 404, 409, 410], true)) {
                return false;
            }

            throw $error;
        }

        if (($current['status'] ?? null) !== 'claimed' || ($current['claim_id'] ?? null) !== $call->claimId) {
            return false;
        }

        $checked = ToolCall::fromArray($current);

        return $checked->id === $call->id
            && $checked->taskId === $call->taskId
            && $checked->subjectRef === $call->subjectRef
            && $checked->reference === $call->reference
            && $checked->conversationId === $call->conversationId
            && $checked->publicRead === $call->publicRead
            && $checked->name === $call->name
            && $checked->version === $call->version
            && $checked->arguments === $call->arguments
            && $checked->expiresAt == $call->expiresAt
            && $checked->expiresAt > new DateTimeImmutable;
    }
}
