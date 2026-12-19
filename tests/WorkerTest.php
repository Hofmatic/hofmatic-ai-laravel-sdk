<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Hofmatic\AI\Tools\ToolRegistry;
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
    ): void {
        $tool = new class($allowExecution, $allowDelivery) implements LocalTool
        {
            public int $checks = 0;

            public int $runs = 0;

            public function __construct(private bool $allowExecution, private bool $allowDelivery) {}

            public function definition(): ToolDefinition
            {
                return new ToolDefinition('lookup', 'Find the fixture.', '1', ['type' => 'object'], 'read');
            }

            public function authorize(ToolCall $call): bool
            {
                self::checkContext($call);

                return ++$this->checks === 1 ? $this->allowExecution : $this->allowDelivery;
            }

            public function execute(ToolCall $call): array
            {
                $this->runs++;

                return ['operation_id' => $call->id, 'value' => 60];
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
        $http = (new Factory)->fake(function (Request $request) use ($call, $claimed, $cancelled, $tool) {
            self::assertSame(['Bearer worker-key'], $request->header('Authorization'));
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                '/api/v1/tool-calls' => Factory::response(['data' => [$call]]),
                '/api/v1/tool-calls/call-1/claim' => Factory::response(['data' => $claimed]),
                '/api/v1/tool-calls/call-1' => $cancelled && $tool->runs > 0
                    ? Factory::response([], 404)
                    : Factory::response(['data' => $claimed]),
                '/api/v1/tool-calls/call-1/complete' => Factory::response(['data' => ['status' => 'completed']]),
                default => self::fail('Unexpected worker route.'),
            };
        });
        $worker = new Worker(new Client($http, 'https://test.example', 'worker-key'), $registry);

        self::assertSame($expired || $cancelled ? 0 : 1, $worker->runOnce('task-1'));
        self::assertSame($expectedRuns, $tool->runs);
        $http->assertSent(fn (Request $request) => str_ends_with($request->url(), '/claim') && $request->body() === '{}');
        if ($expired || $cancelled) {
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
        yield 'permission denied before execution' => [false, false, false, 1, 'tool_forbidden', 0, false];
        yield 'permission removed before delivery' => [true, false, false, 1, 'tool_forbidden', 1, false];
        yield 'claim expired before execution' => [true, true, true, 1, null, 0, false];
        yield 'unsupported tool version' => [true, true, false, 2, 'tool_unavailable', 0, false];
        yield 'task disappears before delivery' => [true, true, false, 1, null, 1, true];
    }
}
