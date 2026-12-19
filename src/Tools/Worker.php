<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use DateTimeImmutable;
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\Fields;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Worker
{
    public function __construct(private readonly Client $client, private readonly ToolRegistry $registry) {}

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

            if ($this->process($path, $call)) {
                $completed++;
            }
        }

        return $completed;
    }

    private function process(string $path, ToolCall $call): bool
    {
        if (! $this->isCurrent($path, $call)) {
            return false;
        }

        $tool = $this->registry->find($call->name, $call->version);
        $outcome = ['error' => 'tool_unavailable'];
        if ($tool !== null) {
            $outcome = ['error' => 'tool_forbidden'];
            if ($tool->authorize($call) && $call->expiresAt > new DateTimeImmutable) {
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

        if (isset($outcome['result']) && ! $tool->authorize($call)) {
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
            && $checked->name === $call->name
            && $checked->version === $call->version
            && $checked->arguments === $call->arguments
            && $checked->expiresAt == $call->expiresAt
            && $checked->expiresAt > new DateTimeImmutable;
    }
}
