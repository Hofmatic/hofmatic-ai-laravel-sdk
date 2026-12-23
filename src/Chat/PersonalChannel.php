<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Hofmatic\AI\Client;
use Hofmatic\AI\Data\ApprovalRequest;
use Hofmatic\AI\Data\DecisionProof;
use Hofmatic\AI\Data\Task;
use Hofmatic\AI\Data\TaskSnapshot;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** Server-to-server transport. The host checks current product permissions before each operation. */
final readonly class PersonalChannel
{
    public function __construct(private Client $client) {}

    public static function payload(Authenticatable $actor, string $purpose, string $target, array $extras = []): string
    {
        $claims = ['purpose' => $purpose, 'reviewer_ref' => (string) $actor->getAuthIdentifier(),
            'expires_at' => now()->addMinutes(2)->timestamp, 'target' => $target];
        foreach (['issuer', 'instance_id', 'environment', 'connection_id', 'organization_ref'] as $name) {
            $claims[$name] = (string) config('hofmatic-ai.'.$name);
        }
        $payload = json_encode($claims + $extras, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($payload) > 4096) {
            throw ValidationException::withMessages(['message' => 'Kort je bericht in of stuur de bijlagen in kleinere groepen.']);
        }

        return $payload;
    }

    public static function proof(Authenticatable $actor, string $purpose, string $target, array $extras = []): DecisionProof
    {
        $key = base64_decode((string) config('hofmatic-ai.approval_private_key'), true);
        abort_unless(is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 503);
        try {
            $payload = self::payload($actor, $purpose, $target, $extras);

            return new DecisionProof(base64_encode($payload), base64_encode(sodium_crypto_sign_detached($payload, $key)));
        } finally {
            sodium_memzero($key);
        }
    }

    public function register(string $scope, array $profile, array $definitions, string $label): array
    {
        $hash = hash('sha256', json_encode([$scope, $profile, $definitions, $label], JSON_THROW_ON_ERROR));
        [$agent, $set] = Cache::remember('hofmatic:profile:'.$hash, now()->addHours(4), fn () => [
            $this->client->post('agents', $profile, 'agent-'.$hash)['id'],
            $definitions ? $this->client->registerToolset($label, array_values($definitions), 'set-'.$hash)['id'] : null,
        ]);

        return [$agent, $set, $hash];
    }

    public function snapshot(Authenticatable $actor, string $id, string $reference, string $subject): TaskSnapshot
    {
        $snapshot = $this->client->snapshot($id, self::proof($actor, 'read_progress', $id), self::proof($actor, 'read_approvals', $id));
        abort_unless($snapshot->task->reference === $reference && $snapshot->task->subjectRef === $subject, 409);

        return $snapshot;
    }

    public function control(Authenticatable $actor, string $id, string $action, array $progress, string $key,
        ?string $message = null, ?array $receipt = null): Task
    {
        $proof = self::proof($actor, $action.'_task', $id, [
            'version' => $progress['revision'], 'binding' => $progress['binding'], 'request_key' => $key, 'choice' => $action,
            ...($message !== null ? ['message' => $message] : []), ...($receipt !== null ? ['receipt' => $receipt] : []),
        ]);

        return match ($action) {
            'cancel' => $this->client->cancelTask($id, $key, $proof),
            'resume' => $this->client->resumeTask($id, $key, $proof),
            'steer' => $this->client->steerTask($id, $proof, $key),
        };
    }

    public function submit(Authenticatable $actor, ApprovalRequest $pending, string $choice, string $key): ApprovalRequest
    {
        abort_unless($pending->status === 'pending' && $pending->expiresAt->getTimestamp() > time()
            && in_array($choice, $pending->choices, true), 409);

        return $this->client->decide($pending->id, self::proof($actor, 'decide_approval', $pending->id, [
            'version' => $pending->version, 'binding' => $pending->binding, 'choice' => $choice, 'request_key' => $key,
        ]), $key);
    }

    public function acknowledge(Authenticatable $actor, ApprovalRequest $pending, string $key,
        ?string $readLabel = null, bool $immediate = false): ApprovalRequest
    {
        abort_unless($pending->receipt && $pending->decision !== null, 409);

        return $this->client->acknowledgeDecision($pending->id, self::proof($actor, 'acknowledge_approval', $pending->id, [
            'version' => $pending->version, 'binding' => $pending->binding, 'choice' => $pending->decision,
            'request_key' => $key, 'receipt' => $pending->receipt,
            ...($readLabel !== null ? ['read_label' => $readLabel] : []),
        ]), $key, $immediate && $pending->decision !== 'deny'
            ? self::proof($actor, 'read_progress', $pending->taskId) : null);
    }

    /** Reconcile an interrupted acknowledgement without creating another decision. */
    public function decide(Authenticatable $actor, string $task, array $review, ?ApprovalRequest $pending,
        string $choice, string $key, ?TaskSnapshot $snapshot, ?string $readLabel = null, bool $immediate = true): ?TaskSnapshot
    {
        $id = $review['id'];
        $expected = $choice === 'deny' ? 'denied' : 'approved';
        if (! $pending) {
            $prior = $this->client->approval($id, self::proof($actor, 'read_approvals', $id));
            abort_unless($prior->taskId === $task && $prior->id === $id && $prior->binding === $review['binding']
                && $prior->decision === $choice && $prior->status === $expected, 409);

            return null;
        }
        abort_unless($pending->id === $id && $pending->taskId === $task && $pending->binding === $review['binding']
            && $pending->operation === $review['operation'] && $pending->expiresAt->getTimestamp() > time()
            && in_array($choice, $review['choices'], true), 409);
        if ($pending->status === 'pending') {
            $pending = $this->submit($actor, $pending, $choice, $key);
        }
        abort_unless($pending->id === $id && $pending->taskId === $task && $pending->binding === $review['binding']
            && $pending->decision === $choice && $pending->receipt, 409);
        $confirmed = $this->acknowledge($actor, $pending, $key.'-ack', $readLabel, $snapshot?->progress !== null && $immediate);
        abort_unless($confirmed->taskId === $task && $confirmed->id === $id && $confirmed->binding === $review['binding']
            && $confirmed->decision === $choice && $confirmed->status === $expected, 409);
        if ($confirmed->ready) {
            $released = $confirmed->ready->task;
            abort_unless($released->reference === $snapshot?->task->reference && $released->subjectRef === $snapshot->task->subjectRef
                && $released->conversationId === $snapshot->task->conversationId && $released->step === $snapshot->task->step, 409);
        }

        return $confirmed->ready;
    }
}
