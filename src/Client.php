<?php

declare(strict_types=1);

namespace Hofmatic\AI;

use Closure;
use Hofmatic\AI\Data\ApprovalRequest;
use Hofmatic\AI\Data\Balance;
use Hofmatic\AI\Data\DecisionProof;
use Hofmatic\AI\Data\DocumentRequest;
use Hofmatic\AI\Data\Task;
use Hofmatic\AI\Data\TaskRequest;
use Hofmatic\AI\Data\TaskResult;
use Hofmatic\AI\Data\TaskSnapshot;
use Hofmatic\AI\Data\Fields;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Hofmatic\AI\Exceptions\TransportException;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;

final class Client
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $origin,
        #[SensitiveParameter] private readonly string $key,
        private readonly bool $allowInsecureHttp = false,
        private readonly int $connectTimeout = 3,
        private readonly int $timeout = 12,
        private readonly int $attempts = 2,
        private readonly int $maximumRetryDelayMs = 1500,
        private readonly ?Closure $resolveWorkerToken = null,
    ) {
        if ($connectTimeout < 1 || $timeout < $connectTimeout || $attempts < 1 || $attempts > 5
            || $maximumRetryDelayMs < 0 || $maximumRetryDelayMs > 30000) {
            throw new InvalidArgumentException('Invalid HofmaticAI timeout or retry configuration.');
        }
    }

    public function get(string $path, array $query = []): array
    {
        return $this->getPage($path, $query)['data'];
    }

    public function matches(string $origin, #[SensitiveParameter] string $key): bool
    {
        return rtrim($this->origin, '/') === rtrim($origin, '/') && hash_equals($this->key, $key);
    }

    /** A signed nonce is consumed once, even if the response never reaches us. */
    public function registerWorker(#[SensitiveParameter] array $input, ?string $registrationId = null): array
    {
        $path = 'worker-registrations'.($registrationId === null ? '' : '/'.self::segment($registrationId).'/token');
        $url = $this->url($path);
        $response = $this->send(fn (PendingRequest $request) => $request->post($url, $input), retry: false);

        return $this->envelope($response)['data'];
    }

    /** Read one prepared source with the worker key while this tool call is claimed. */
    public function publicSource(ToolCall $call, int $index): array
    {
        if ($index < 0 || $index > 7) {
            throw new InvalidArgumentException('Invalid source index.');
        }
        $data = $this->get('tool-calls/'.self::segment($call->id), [
            'public_item' => $index, 'claim_id' => $call->claimId,
        ]);
        if (($data['id'] ?? null) !== $call->id || ($data['index'] ?? null) !== $index
            || ! is_array($item = $data['item'] ?? null)) {
            throw new ProtocolException('Unexpected source response.');
        }
        if (isset($item['document'])) {
            $content = $item['content'] ?? null;
            $pages = $item['page_text'] ?? null;
            if (! is_string($content) || strlen($content) > 11184812
                || ! is_string($bytes = base64_decode($content, true)) || strlen($bytes) > 8388608
                || ! str_starts_with($bytes, '%PDF-') || hash('sha256', $bytes) !== $item['document']
                || ! is_array($pages) || ! array_is_list($pages) || ! $pages || count($pages) > 100
                || count($pages) !== ($item['pages'] ?? null) || array_filter($pages, fn ($page) => ! is_string($page))
                || trim(implode('', $pages)) === '') {
                throw new ProtocolException('Invalid source document.');
            }
            $item['content'] = $bytes;
        }

        return $item;
    }

    /** @return array{data: array, meta: array} */
    public function getPage(string $path, array $query = []): array
    {
        $url = $this->url($path);

        return $this->envelope($this->send(fn (PendingRequest $request) => $request->get($url, $query)));
    }

    public function post(string $path, #[SensitiveParameter] array $input, string $idempotencyKey): array
    {
        return $this->mutate('POST', $path, $input, $idempotencyKey);
    }

    public function patch(string $path, #[SensitiveParameter] array $input, string $idempotencyKey): array
    {
        return $this->mutate('PATCH', $path, $input, $idempotencyKey);
    }

    public function delete(string $path, string $idempotencyKey): array
    {
        $url = $this->url($path);
        $response = $this->send(fn (PendingRequest $request) => $request->send('DELETE', $url), $idempotencyKey);

        return $response->status() === 204 ? [] : $this->envelope($response)['data'];
    }

    public function startTask(#[SensitiveParameter] TaskRequest $task, string $idempotencyKey): Task
    {
        return Task::fromArray($this->post('tasks', $task->toArray(), $idempotencyKey));
    }

    public function task(string $id): Task
    {
        return Task::fromArray($this->get('tasks/'.self::segment($id)));
    }

    public function snapshot(string $id, #[SensitiveParameter] DecisionProof $progress,
        #[SensitiveParameter] DecisionProof $approvals): TaskSnapshot
    {
        $url = $this->url('tasks/'.self::segment($id));
        $response = $this->send(fn (PendingRequest $request) => $request
            ->withHeader('X-Hofmatic-Approvals-Proof', $approvals->header())->get($url), proof: $progress);
        return self::readSnapshot($id, $this->envelope($response)['data']);
    }

    private static function readSnapshot(string $id, array $data): TaskSnapshot
    {
        $task = Task::fromArray($data);
        if ($task->id !== $id) {
            throw new ProtocolException('Unexpected task in snapshot.');
        }
        // A server without combined reads returns only the public task shape.
        // Never downgrade a denied request or a malformed personal response.
        if (! array_key_exists('snapshot', $data)) {
            return new TaskSnapshot($task, null, null);
        }
        $snapshot = $data['snapshot'];
        if (! is_array($snapshot['progress'] ?? null) || ! is_array($snapshot['approvals'] ?? null)
            || ! array_is_list($snapshot['approvals'])) {
            throw new ProtocolException('HofmaticAI returned an incomplete snapshot.');
        }
        $items = [];
        foreach ($snapshot['approvals'] as $entry) {
            $item = ApprovalRequest::fromArray($entry);
            if ($item->taskId !== $id || isset($items[$item->id])) {
                throw new ProtocolException('Unexpected approval in snapshot.');
            }
            $items[$item->id] = $item;
        }

        return new TaskSnapshot($task, self::checkedProgress($snapshot['progress']), array_values($items));
    }

    public function cancelTask(string $id, string $idempotencyKey, #[SensitiveParameter] ?DecisionProof $proof = null): Task
    {
        return Task::fromArray($this->post('tasks/'.self::segment($id).'/cancel', $proof?->toArray() ?? [], $idempotencyKey));
    }

    public function resumeTask(string $id, string $idempotencyKey, #[SensitiveParameter] ?DecisionProof $proof = null): Task
    {
        return Task::fromArray($this->post('tasks/'.self::segment($id).'/resume', $proof?->toArray() ?? [], $idempotencyKey));
    }

    /** @return array{revision: int, binding: string, prompt: ?array, tool?: array} */
    public function progress(string $taskId, #[SensitiveParameter] DecisionProof $proof): array
    {
        return self::checkedProgress($this->getPersonal('task-progress/'.self::segment($taskId), $proof));
    }

    private static function checkedProgress(array $progress): array
    {
        if (! is_int($progress['revision'] ?? null) || $progress['revision'] < 1
            || ! is_string($progress['binding'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $progress['binding']) !== 1
            || ! array_key_exists('prompt', $progress) || ($progress['prompt'] !== null && ! is_array($progress['prompt']))) {
            throw new ProtocolException('HofmaticAI returned invalid task progress.');
        }

        return $progress;
    }

    public function steerTask(string $taskId, #[SensitiveParameter] DecisionProof $proof, string $idempotencyKey): Task
    {
        return Task::fromArray($this->post('tasks/'.self::segment($taskId).'/steer', $proof->toArray(), $idempotencyKey));
    }

    public function result(string $id, #[SensitiveParameter] ?DecisionProof $proof = null): TaskResult
    {
        $path = 'results/'.self::segment($id);

        return TaskResult::fromArray($proof === null ? $this->get($path) : $this->getPersonal($path, $proof));
    }

    public function balance(): Balance
    {
        return Balance::fromArray($this->get('ai-balance'));
    }

    public function registerDocument(DocumentRequest $document, string $idempotencyKey): array
    {
        return $this->post('documents', $document->toArray(), $idempotencyKey);
    }

    /** @param list<ToolDefinition> $tools */
    public function registerToolset(string $name, array $tools, string $idempotencyKey): array
    {
        return $this->post('toolsets', [
            'name' => $name,
            'tools' => array_map(fn (ToolDefinition $tool) => $tool->toArray(), $tools),
        ], $idempotencyKey);
    }

    /** @return list<ApprovalRequest> */
    public function approvals(#[SensitiveParameter] DecisionProof $proof, array $query = []): array
    {
        return array_map(ApprovalRequest::fromArray(...), $this->getPersonal('approval-requests', $proof, $query));
    }

    public function approval(string $id, #[SensitiveParameter] DecisionProof $proof): ApprovalRequest
    {
        return ApprovalRequest::fromArray($this->getPersonal('approval-requests/'.self::segment($id), $proof));
    }

    public function decide(string $id, #[SensitiveParameter] DecisionProof $proof, string $idempotencyKey): ApprovalRequest
    {
        return ApprovalRequest::fromArray($this->post('approval-requests/'.self::segment($id).'/decide', $proof->toArray(), $idempotencyKey));
    }

    public function acknowledgeDecision(string $id, #[SensitiveParameter] DecisionProof $proof, string $idempotencyKey,
        #[SensitiveParameter] ?DecisionProof $progress = null): ApprovalRequest
    {
        $url = $this->url('approval-requests/'.self::segment($id).'/acknowledge');
        $response = $this->send(fn (PendingRequest $request) => $request->post($url, $proof->toArray()),
            $idempotencyKey, proof: $progress);
        $data = $this->envelope($response)['data'];
        $ready = null;
        if (array_key_exists('ready', $data)) {
            $ready = self::readSnapshot(Fields::text($data, 'task_id'), Fields::array($data, 'ready'));
            if (! $progress || ($data['id'] ?? null) !== $id || ($data['status'] ?? null) !== 'approved'
                || ! in_array($data['decision'] ?? null, ['allow_once', 'allow_always'], true)
                || $ready->progress === null || isset($ready->progress['read_group'])
                || $ready->task->status !== 'waiting_for_tool' || $ready->task->step === null) {
                throw new ProtocolException('Unexpected worker step in decision receipt.');
            }
        }

        return ApprovalRequest::fromArray($data, $ready);
    }

    public function permissions(#[SensitiveParameter] DecisionProof $proof, array $query = []): array
    {
        return $this->getPersonal('agent-permissions', $proof, $query);
    }

    public function configurePermission(string $id, #[SensitiveParameter] DecisionProof $proof, string $idempotencyKey): array
    {
        return $this->post('agent-permissions/'.self::segment($id).'/configure', $proof->toArray(), $idempotencyKey);
    }

    /** @param resource $contents A freshly opened stream positioned at the first byte. */
    public function uploadDocument(string $documentId, #[SensitiveParameter] mixed $contents, string $idempotencyKey): array
    {
        if (! is_resource($contents) || get_resource_type($contents) !== 'stream') {
            throw new InvalidArgumentException('A readable document stream is required.');
        }

        $url = $this->url('documents/'.self::segment($documentId).'/content');
        $response = $this->send(
            fn (PendingRequest $request) => $request->withBody($contents, 'application/octet-stream')->send('PUT', $url),
            $idempotencyKey,
            retry: false,
        );

        return $response->status() === 204 ? [] : $this->envelope($response)['data'];
    }

    public function artifacts(string $taskId, #[SensitiveParameter] ?DecisionProof $proof = null, array $query = []): array
    {
        $query = ['task_id' => $taskId] + $query;

        return $proof === null ? $this->get('artifacts', $query) : $this->getPersonal('artifacts', $proof, $query);
    }

    public function artifact(string $artifactId, #[SensitiveParameter] ?DecisionProof $proof = null): array
    {
        $path = 'artifacts/'.self::segment($artifactId);

        return $proof === null ? $this->get($path) : $this->getPersonal($path, $proof);
    }

    public function downloadArtifact(string $artifactId, #[SensitiveParameter] ?DecisionProof $proof = null): StreamInterface
    {
        $url = $this->url('artifacts/'.self::segment($artifactId).'/content');
        $response = $this->send(
            fn (PendingRequest $request) => $request->accept('*/*')->withOptions(['stream' => true])->get($url),
            proof: $proof,
        );

        return $response->toPsrResponse()->getBody();
    }

    public static function segment(string $identifier): string
    {
        if (! preg_match('/\A[A-Za-z0-9_~-][A-Za-z0-9_.~-]*\z/', $identifier)) {
            throw new InvalidArgumentException('Invalid HofmaticAI resource identifier.');
        }

        return $identifier;
    }

    public function getPersonal(string $path, #[SensitiveParameter] DecisionProof $proof, array $query = []): array
    {
        $url = $this->url($path);
        $response = $this->send(fn (PendingRequest $request) => $request->get($url, $query), proof: $proof);

        return $this->envelope($response)['data'];
    }

    private function mutate(string $method, string $path, #[SensitiveParameter] array $input, string $idempotencyKey): array
    {
        $url = $this->url($path);
        $response = $this->send(fn (PendingRequest $request) => $request
            ->send($method, $url, ['json' => $input === [] ? (object) [] : $input]), $idempotencyKey);

        return $this->envelope($response)['data'];
    }

    private function url(string $path): string
    {
        $origin = parse_url($this->origin);
        $scheme = $origin['scheme'] ?? null;
        if (! filter_var($this->origin, FILTER_VALIDATE_URL) || empty($origin['host'])
            || ($scheme !== 'https' && ! ($scheme === 'http' && $this->allowInsecureHttp))
            || (isset($origin['path']) && $origin['path'] !== '/')
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($origin ?: [])) !== []) {
            throw new InvalidArgumentException('HOFMATIC_AI_URL must identify an HTTPS installation origin.');
        }

        $path = str_starts_with($path, '/') ? substr($path, 1) : $path;
        if (! preg_match('#\A[A-Za-z0-9_~-][A-Za-z0-9_.~/-]*\z#', $path)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)|//~', $path)
            || str_ends_with($path, '/')
            || $path === 'api/v1' || str_starts_with($path, 'api/v1/')) {
            throw new InvalidArgumentException('HofmaticAI paths must be relative to API v1.');
        }

        return rtrim($this->origin, '/').'/api/v1/'.$path;
    }

    private function send(
        Closure $operation,
        ?string $idempotencyKey = null,
        bool $retry = true,
        #[SensitiveParameter] ?DecisionProof $proof = null,
    ): Response {
        if ($idempotencyKey !== null && ! preg_match('/\A[\x21-\x7e]{8,255}\z/', $idempotencyKey)) {
            throw new InvalidArgumentException('HofmaticAI mutations require a valid idempotency key.');
        }

        $attempts = $retry ? $this->attempts : 1;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $token = $this->resolveWorkerToken ? ($this->resolveWorkerToken)() : $this->key;
            if (! preg_match('/\A[\x21-\x7e]+\z/', $token)) {
                throw new InvalidArgumentException('A valid HofmaticAI API key must be configured.');
            }
            $request = $this->http->acceptJson()
                ->withToken($token)
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->withoutRedirecting();
            if ($idempotencyKey !== null) {
                $request->withHeader('Idempotency-Key', $idempotencyKey);
            }
            if ($proof !== null) {
                $request->withHeader('X-Hofmatic-Person-Proof', $proof->header());
            }

            try {
                $response = $operation($request);
            } catch (ConnectionException) {
                if ($attempt === $attempts) {
                    throw new TransportException;
                }

                $this->backoff($attempt, null);

                continue;
            }

            if ($response->successful()) {
                return $response;
            }

            $error = $this->error($response, $attempt);
            if ($attempt === $attempts || ! $error->isTemporary()
                || ! $this->backoff($attempt, $error->retryAfterSeconds)) {
                throw $error;
            }
        }

        throw new TransportException;
    }

    private function envelope(Response $response): array
    {
        $data = $response->json('data');
        $meta = $response->json('meta');
        if (! is_array($data) || ($meta !== null && ! is_array($meta))) {
            throw new ProtocolException('HofmaticAI returned an invalid success envelope.');
        }

        return ['data' => $data, 'meta' => $meta ?? []];
    }

    private function error(Response $response, int $attempt): ApiException
    {
        $code = $response->json('error.code') ?? $response->json('code');
        $retryAfter = trim($response->header('Retry-After'));
        $seconds = ctype_digit($retryAfter) ? (int) $retryAfter : null;
        if ($seconds === null && $retryAfter !== '' && ($deadline = strtotime($retryAfter)) !== false) {
            $seconds = max(0, $deadline - time());
        }

        return new ApiException(
            $response->status(),
            is_string($code) && preg_match('/\A[a-zA-Z0-9_.:-]{1,100}\z/', $code) ? $code : null,
            $seconds,
            $attempt,
        );
    }

    private function backoff(int $attempt, ?int $retryAfterSeconds): bool
    {
        if ($retryAfterSeconds !== null && $retryAfterSeconds > $this->maximumRetryDelayMs / 1000) {
            return false;
        }

        $delay = $retryAfterSeconds === null
            ? min($this->maximumRetryDelayMs, 100 * (2 ** ($attempt - 1)))
            : $retryAfterSeconds * 1000;
        usleep($delay * 1000);

        return true;
    }
}
