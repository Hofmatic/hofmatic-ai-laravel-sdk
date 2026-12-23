<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Exceptions\ProtocolException;
use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\Tools\ToolSuperseded;
use Hofmatic\AI\Tools\VerifiesReadResult;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function test_worker_checks_claim_and_local_access_before_returning_a_result(
        bool $allowExecution,
        bool $allowDelivery,
        bool $expired,
        int $version,
        ?string $expectedError,
        int $expectedRuns,
        bool $cancelled,
        ?bool $publicRead = null,
        ?int $changePublicReadOnCheck = null,
        ?string $supersededAt = null,
        bool $direct = false,
    ): void {
        $tool = new class($allowExecution, $allowDelivery, $publicRead ?? false, $supersededAt) implements LocalTool, VerifiesReadResult
        {
            public int $checks = 0;

            public int $runs = 0;

            public function __construct(
                private bool $allowExecution,
                private bool $allowDelivery,
                private bool $publicRead,
                private ?string $supersededAt,
            ) {}

            public function definition(): ToolDefinition
            {
                return new ToolDefinition('lookup', 'Find the fixture.', '1', ['type' => 'object'], 'read');
            }

            public function authorize(ToolCall $call): bool
            {
                self::checkContext($call);
                TestCase::assertSame($this->publicRead, $call->publicRead);
                $firstCheck = ++$this->checks === 1;
                if ($this->supersededAt === ($firstCheck ? 'authorization' : 'reauthorization')) {
                    throw new ToolSuperseded;
                }

                return $firstCheck ? $this->allowExecution : $this->allowDelivery;
            }

            public function execute(ToolCall $call): array
            {
                $this->runs++;
                if ($this->supersededAt === 'execution') {
                    throw new ToolSuperseded;
                }

                return ['operation_id' => $call->id, 'value' => 60];
            }

            public function stillVisible(ToolCall $call, array $result): bool
            {
                if ($this->supersededAt === 'result recheck') {
                    throw new ToolSuperseded;
                }

                return true;
            }

            private static function checkContext(ToolCall $call): void
            {
                TestCase::assertSame('local-ref', $call->reference);
                TestCase::assertSame('opaque-subject', $call->subjectRef);
                TestCase::assertSame('conversation-1', $call->conversationId);
            }
        };
        $registry = new ToolRegistry;
        $registry->register($tool);
        $call = [
            'id' => 'call-1', 'task_id' => 'task-1', 'reference' => 'local-ref', 'subject_ref' => 'opaque-subject',
            'name' => 'lookup', 'version' => $version, 'arguments' => ['field' => 'term'],
            'status' => 'pending', 'conversation_id' => 'conversation-1',
        ];
        $claimed = array_replace($call, [
            'status' => 'claimed', 'claim_id' => 'claim-1',
            'expires_at' => gmdate(DATE_ATOM, time() + ($expired ? -10 : 120)),
        ]);
        if ($publicRead !== null) {
            $claimed['public_read'] = $publicRead;
        }
        $checks = 0;
        $http = (new Factory)->fake(function (Request $request) use ($call, $claimed, $cancelled, $tool, $changePublicReadOnCheck, &$checks) {
            self::assertSame(['Bearer worker-key'], $request->header('Authorization'));
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/tool-calls/call-1' && ++$checks === $changePublicReadOnCheck) {
                if ($claimed['public_read'] ?? false) {
                    unset($claimed['public_read']);
                } else {
                    $claimed['public_read'] = true;
                }

                return Factory::response(['data' => $claimed]);
            }

            return match ($path) {
                '/api/v1/tool-calls' => Factory::response(['data' => [$call]]),
                '/api/v1/tool-calls/task-1/claim-next', '/api/v1/tool-calls/call-1/claim' => Factory::response(['data' => $claimed]),
                '/api/v1/tool-calls/call-1' => $cancelled && $tool->runs > 0
                    ? Factory::response([], 404)
                    : Factory::response(['data' => $claimed]),
                '/api/v1/tool-calls/call-1/complete' => Factory::response(['data' => ['status' => 'completed']]),
                default => self::fail('Unexpected worker route.'),
            };
        });
        $worker = new Worker(new Client($http, 'https://test.example', 'worker-key'), $registry);

        $terminated = $expired || $cancelled || $changePublicReadOnCheck !== null || $supersededAt !== null;
        if ($direct) {
            $task = new Hofmatic\AI\Data\Task('task-1', 'local-ref', 'opaque-subject', 'waiting_for_tool',
                'conversation-1', null, new DateTimeImmutable, new DateTimeImmutable, step: 0);
            self::assertSame($terminated ? 0 : 1, $worker->runReady(new Hofmatic\AI\Data\TaskSnapshot($task, [], [])));
            $http->assertSent(fn (Request $request) => str_ends_with($request->url(), '/task-1/claim-next') && $request->data() === ['step' => 0]);
            $http->assertSentCount($terminated ? 2 : 3);
        } else {
            self::assertSame($terminated ? 0 : 1, $worker->runOnce('task-1'));
            $http->assertSent(fn (Request $request) => str_ends_with($request->url(), '/claim') && $request->body() === '{}');
        }
        self::assertSame($expectedRuns, $tool->runs);
        if ($terminated) {
            $http->assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/complete'));

            return;
        }

        $expectedOutcome = $expectedError === null
            ? ['result' => ['operation_id' => 'call-1', 'value' => 60]]
            : ['error' => $expectedError];
        $http->assertSent(fn (Request $request) => str_ends_with($request->url(), '/complete')
            && json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) === ['claim_id' => 'claim-1'] + $expectedOutcome
            && $request->header('Idempotency-Key') === ['complete-claim-1']);
    }

    public static function outcomes(): iterable
    {
        yield 'valid' => [true, true, false, 1, null, 1, false];
        yield 'direct' => [true, true, false, 1, null, 1, false, null, null, null, true];
        yield 'direct cancelled' => [true, true, false, 1, null, 1, true, null, null, null, true];
        yield 'direct revoked' => [true, false, false, 1, 'tool_forbidden', 1, false, null, null, null, true];
        yield 'permission denied before execution' => [false, false, false, 1, 'tool_forbidden', 0, false];
        yield 'permission removed before delivery' => [true, false, false, 1, 'tool_forbidden', 1, false];
        yield 'claim expired before execution' => [true, true, true, 1, null, 0, false];
        yield 'unsupported tool version' => [true, true, false, 2, 'tool_unavailable', 0, false];
        yield 'task disappears before delivery' => [true, true, false, 1, null, 1, true];
        yield 'stable public read' => [true, true, false, 1, null, 1, false, true];
        yield 'explicit false' => [true, true, false, 1, null, 1, false, false];
        yield 'public read elevated before execution' => [true, true, false, 1, null, 0, false, null, 1];
        yield 'public read removed before delivery' => [true, true, false, 1, null, 1, false, true, 2];
        yield 'superseded during authorization' => [true, true, false, 1, null, 0, false, null, null, 'authorization'];
        yield 'superseded during execution' => [true, true, false, 1, null, 1, false, null, null, 'execution'];
        yield 'superseded during reauthorization' => [true, true, false, 1, null, 1, false, null, null, 'reauthorization'];
        yield 'superseded during result recheck' => [true, true, false, 1, null, 1, false, null, null, 'result recheck'];
    }

    #[DataProvider('invalidPublicReadValues')]
    public function test_tool_call_rejects_non_boolean_public_read(mixed $value): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('invalid public_read field');
        ToolCall::fromArray([
            'id' => 'call-1', 'task_id' => 'task-1', 'reference' => 'local-ref', 'subject_ref' => 'opaque-subject',
            'name' => 'lookup', 'version' => '1', 'arguments' => [], 'claim_id' => 'claim-1',
            'expires_at' => '2030-01-01T00:00:00Z', 'public_read' => $value,
        ]);
    }

    public static function invalidPublicReadValues(): iterable
    {
        yield 'string' => ['true'];
        yield 'integer' => [1];
        yield 'null' => [null];
    }
}
