<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Data\DecisionProof;
use Hofmatic\AI\Data\DocumentReference;
use Hofmatic\AI\Data\TaskRequest;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    public function test_worker_reads_only_the_requested_item_and_checks_original_bytes(): void
    {
        $http = (new Factory)->preventStrayRequests();
        $call = new \Hofmatic\AI\Tools\ToolCall('tool-1', 'task-1', 'a', 'b', 'lees_openbaar', '1',
            'claim-1', [], new DateTimeImmutable('+1 minute'));
        $bytes = "%PDF-1.6\n\x00\xff";
        $item = ['document' => hash('sha256', $bytes), 'content' => base64_encode($bytes),
            'pages' => 1, 'page_text' => ['Test']];
        $data = ['id' => 'tool-1', 'index' => 0, 'item' => $item];
        $http->fake(['https://test.example/api/v1/tool-calls/tool-1*' => $http->sequence()
            ->push(['data' => $data])
            ->push(['data' => ['index' => 1] + $data])
            ->push(['data' => ['item' => ['document' => str_repeat('b', 64)] + $item] + $data])]);
        $client = new Client($http, 'https://test.example/', 'worker-key');
        self::assertSame($bytes, $client->publicSource($call, 0)['content']);
        foreach (['wrong item', 'changed bytes'] as $error) {
            try {
                $client->publicSource($call, 0);
                self::fail($error);
            } catch (ProtocolException) {
                self::addToAssertionCount(1);
            }
        }
        $http->assertSentCount(3);
        $http->assertSent(fn (Request $request) => $request['claim_id'] === 'claim-1'
            && (string) $request['public_item'] === '0' && $request->hasHeader('Authorization', 'Bearer worker-key'));
    }

    public function test_task_retries_preserve_identity_and_decode_typed_data(): void
    {
        $http = (new Factory)->preventStrayRequests();
        $http->fake([
            'https://test.example/api/v1/tasks' => $http->sequence()
                ->push(['error' => ['code' => 'temporarily_unavailable']], 503)
                ->push(['data' => [
                    'id' => 'task-1', 'reference' => 'local-1', 'subject_ref' => 'opaque-subject',
                    'status' => 'queued', 'conversation_id' => null, 'result_id' => null,
                    'created_at' => '2026-12-19T11:00:00Z', 'updated_at' => '2026-12-19T11:00:00Z',
                ]], 201),
        ]);
        $client = new Client($http, 'https://test.example/', 'test-key', maximumRetryDelayMs: 0);

        $task = $client->startTask(new TaskRequest('local-1', 'Read fixture', 'opaque-subject', maxSteps: 3), 'same-post-key');

        self::assertSame('task-1', $task->id);
        self::assertFalse($task->isTerminal());
        $http->assertSentCount(2);
        foreach ($http->recorded() as [$request]) {
            self::assertSame(['Bearer test-key'], $request->header('Authorization'));
            self::assertSame(['same-post-key'], $request->header('Idempotency-Key'));
            self::assertSame([
                'reference' => 'local-1', 'instruction' => 'Read fixture', 'subject_ref' => 'opaque-subject', 'max_steps' => 3,
            ], $request->data());
        }
    }

    public function test_a_denial_after_an_uncertain_attempt_is_distinguishable_from_an_initial_refusal(): void
    {
        $http = (new Factory)->preventStrayRequests();
        $http->fake(['https://test.example/api/v1/tasks' => $http->sequence()
            ->push([], 403)->push([], 504)->push([], 403)]);
        $client = new Client($http, 'https://test.example', 'test-key', maximumRetryDelayMs: 0);

        foreach ([1, 2] as $attempts) {
            try {
                $client->post('tasks', ['reference' => 'test-'.$attempts], 'request-key-'.$attempts);
                self::fail('An explicit refusal must be observable.');
            } catch (ApiException $error) {
                self::assertSame(403, $error->status);
                self::assertSame($attempts, $error->attemptsMade);
            }
        }
        $http->assertSentCount(3);
    }

    public function test_rate_limit_with_long_wait_is_returned_without_retry(): void
    {
        $http = (new Factory)->fake(fn () => Factory::response(['error' => ['code' => 'rate_limited']], 429, ['Retry-After' => '120']));
        $client = new Client($http, 'https://test.example', 'test-key');

        try {
            $client->get('/context');
            self::fail('Expected rate limit.');
        } catch (ApiException $error) {
            self::assertSame(429, $error->status);
            self::assertSame('rate_limited', $error->errorCode);
            self::assertSame(120, $error->retryAfterSeconds);
        }

        $http->assertSentCount(1);
    }

    public function test_task_submits_versioned_documents_and_balance_keeps_fractional_tokens(): void
    {
        $request = new TaskRequest(
            'local-1',
            'Read fixture',
            'opaque-subject',
            documentIds: [new DocumentReference('document-1', 'version-2')],
        );
        self::assertSame([['id' => 'document-1', 'version' => 'version-2']], $request->toArray()['document_ids']);

        $http = (new Factory)->fake(fn () => Factory::response(['data' => [
            'week_remaining_percent' => 40,
            'extra_tokens' => 120.25,
            'renews_at' => '2026-12-21T00:00:00+01:00',
        ]]));
        $balance = (new Client($http, 'https://test.example', 'test-key'))->balance();

        self::assertSame(120.25, $balance->extraTokens);
        self::assertSame(40.0, $balance->weekRemainingPercent);
        self::assertSame('2026-12-21T00:00:00+01:00', $balance->renewsAt->format(DATE_ATOM));
    }

    public function test_personal_header_and_mutation_envelope_are_kept_separate(): void
    {
        $approval = [
            'id' => 'approval-1', 'task_id' => 'task-1', 'kind' => 'access', 'operation' => 'read',
            'status' => 'open', 'version' => 1, 'binding' => 'binding-1', 'choices' => ['allow_once', 'deny'],
            'expires_at' => '2026-12-19T12:30:00Z',
        ];
        $http = (new Factory)->fake(fn (Request $request) => Factory::response(['data' => $request->method() === 'GET'
            ? $approval : array_replace($approval, ['status' => 'awaiting_confirmation', 'receipt' => 'receipt-1'])]));
        $client = new Client($http, 'https://test.example', 'test-key');
        $proof = new DecisionProof('cGF5bG9hZA==', 'c2lnbmF0dXJl');

        self::assertSame('open', $client->approval('approval-1', $proof)->status);
        self::assertSame('receipt-1', $client->decide('approval-1', $proof, 'decision-1')->receipt);
        [$read, $write] = $http->recorded()->map(fn ($pair) => $pair[0])->all();
        self::assertSame(['cGF5bG9hZA==.c2lnbmF0dXJl'], $read->header('X-Hofmatic-Person-Proof'));
        self::assertSame([], $write->header('X-Hofmatic-Person-Proof'));
        self::assertSame(['decision-1'], $write->header('Idempotency-Key'));
        self::assertSame(['proof' => ['payload' => 'cGF5bG9hZA==', 'signature' => 'c2lnbmF0dXJl']], $write->data());
    }

    public function test_acknowledgment_returns_the_released_step_only_with_a_separate_progress_proof(): void
    {
        $approval = [
            'id' => 'approval-1', 'task_id' => 'task-1', 'kind' => 'access', 'operation' => 'read',
            'status' => 'approved', 'version' => 3, 'binding' => 'binding-1', 'choices' => [],
            'decision' => 'allow_once', 'expires_at' => '2026-12-19T12:30:00Z',
            'ready' => ['id' => 'task-1', 'subject_ref' => 'subject', 'reference' => 'task-ref',
                'status' => 'waiting_for_tool', 'step' => 0, 'created_at' => '2026-12-19T11:00:00Z',
                'updated_at' => '2026-12-19T11:00:00Z', 'snapshot' => [
                    'progress' => ['revision' => 1, 'binding' => str_repeat('a', 64), 'prompt' => null],
                    'approvals' => [],
                ]],
        ];
        $http = (new Factory)->preventStrayRequests();
        $http->fakeSequence('https://test.example/api/v1/approval-requests/approval-1/acknowledge')
            ->push(['data' => $approval])->push(['data' => array_replace_recursive($approval, ['ready' => ['id' => 'other']])]);
        $client = new Client($http, 'https://test.example', 'test-key');
        $proof = new DecisionProof('cGF5bG9hZA==', 'c2lnbmF0dXJl');
        $read = new DecisionProof('cmV2aWV3', 'c2lnbmF0dXJl');
        $receipt = $client->acknowledgeDecision('approval-1', $proof, 'acknowledge-1', $read);
        self::assertSame(0, $receipt->ready->task->step);
        $http->assertSentCount(1);
        [[$sent]] = $http->recorded()->all();
        self::assertSame([$read->header()], $sent->header('X-Hofmatic-Person-Proof'));
        self::assertSame($proof->toArray(), $sent->data());
        $this->expectException(Hofmatic\AI\Exceptions\ProtocolException::class);
        $client->acknowledgeDecision('approval-1', $proof, 'acknowledge-1', $read);
    }

    public function test_task_snapshot_sends_both_proofs_once_and_rejects_an_incomplete_response(): void
    {
        $task = ['id' => 'task-1', 'subject_ref' => 'subject', 'reference' => 'task-ref',
            'status' => 'queued', 'created_at' => '2026-12-19T11:00:00Z', 'updated_at' => '2026-12-19T11:00:00Z'];
        $progress = ['revision' => 1, 'binding' => str_repeat('a', 64), 'prompt' => null];
        $http = (new Factory)->preventStrayRequests();
        $http->fakeSequence('https://test.example/api/v1/tasks/task-1')
            ->push(['data' => $task + ['snapshot' => ['progress' => $progress, 'approvals' => []]]])
            ->push(['data' => $task + ['snapshot' => ['progress' => $progress]]]);
        $client = new Client($http, 'https://test.example', 'test-key');
        $first = new DecisionProof('cGF5bG9hZA==', 'c2lnbmF0dXJl');
        $second = new DecisionProof('cmV2aWV3', 'c2lnbmF0dXJl');
        self::assertSame($progress, $client->snapshot('task-1', $first, $second)->progress);
        $http->assertSentCount(1);
        [[$read]] = $http->recorded()->all();
        self::assertSame([$first->header()], $read->header('X-Hofmatic-Person-Proof'));
        self::assertSame([$second->header()], $read->header('X-Hofmatic-Approvals-Proof'));
        $this->expectException(Hofmatic\AI\Exceptions\ProtocolException::class);
        $client->snapshot('task-1', $first, $second);
    }

    public function test_interactive_task_progress_and_steering_use_separate_proof_transports(): void
    {
        $http = (new Factory)->preventStrayRequests()->fake([
            'https://test.example/api/v1/task-progress/task-1' => Factory::response(['data' => [
                'revision' => 1, 'binding' => str_repeat('a', 64), 'prompt' => null,
            ]]),
            'https://test.example/api/v1/tasks/task-1/steer' => Factory::response(['data' => [
                'id' => 'task-1', 'subject_ref' => 'subject', 'reference' => 'task-ref',
                'status' => 'queued', 'created_at' => '2026-12-19T11:00:00Z', 'updated_at' => '2026-12-19T11:00:00Z',
            ]]),
        ]);
        $proof = new DecisionProof('cGF5bG9hZA==', 'c2lnbmF0dXJl');
        $client = new Client($http, 'https://test.example', 'test-key');
        self::assertSame(1, $client->progress('task-1', $proof)['revision']);
        self::assertSame('task-1', $client->steerTask('task-1', $proof, 'direction-test')->id);
        [[$read], [$write]] = $http->recorded()->all();
        self::assertSame([$proof->header()], $read->header('X-Hofmatic-Person-Proof'));
        self::assertSame([], $write->header('X-Hofmatic-Person-Proof'));
        self::assertSame(['direction-test'], $write->header('Idempotency-Key'));
        self::assertSame($proof->toArray(), $write->data());
        self::assertSame(32, (new TaskRequest('local', 'Research', 'subject', context: ['interactive' => true], maxSteps: 32))->toArray()['max_steps']);
        $this->expectException(InvalidArgumentException::class);
        new TaskRequest('local', 'Research', 'subject', context: ['interactive' => true], maxSteps: 33);
    }

    public function test_cancel_and_resume_accept_personal_proof_and_keep_legacy_bodies_empty(): void
    {
        $http = (new Factory)->fake(fn () => Factory::response(['data' => [
            'id' => 'task-1', 'subject_ref' => 'subject', 'reference' => 'task-ref',
            'status' => 'queued', 'created_at' => '2026-12-19T11:00:00Z', 'updated_at' => '2026-12-19T11:00:00Z',
        ]]));
        $proof = new DecisionProof('cGF5bG9hZA==', 'c2lnbmF0dXJl');
        $client = new Client($http, 'https://test.example', 'test-key');
        $client->cancelTask('task-1', 'cancel-key', $proof);
        $client->resumeTask('task-1', 'resume-key', $proof);
        $client->cancelTask('task-1', 'legacy-key');
        [[$cancel], [$resume], [$legacy]] = $http->recorded()->all();
        self::assertSame('https://test.example/api/v1/tasks/task-1/cancel', $cancel->url());
        self::assertSame('https://test.example/api/v1/tasks/task-1/resume', $resume->url());
        self::assertSame($proof->toArray(), $cancel->data());
        self::assertSame($proof->toArray(), $resume->data());
        self::assertSame([], $legacy->data());
    }

    public function test_document_bodies_are_transferred_without_json_encoding(): void
    {
        $http = (new Factory)->fake(fn (Request $request) => $request->method() === 'PUT'
            ? Factory::response(['data' => ['status' => 'usable']])
            : Factory::response("artefact\0bytes"));
        $client = new Client($http, 'https://test.example', 'test-key');
        $source = fopen('php://temp', 'w+b');
        fwrite($source, "source\0bytes");
        rewind($source);

        self::assertSame('usable', $client->uploadDocument('document-1', $source, 'upload-1')['status']);
        $body = $client->downloadArtifact('artifact-1');
        self::assertSame("artefact\0bytes", $body->getContents());
        $body->close();
        [[$upload], [$download]] = $http->recorded()->all();
        self::assertSame(['application/octet-stream'], $upload->header('Content-Type'));
        self::assertSame("source\0bytes", $upload->body());
        self::assertSame('https://test.example/api/v1/artifacts/artifact-1/content', $download->url());
    }

    public function test_task_result_keeps_top_level_evidence_and_artifact_references(): void
    {
        $data = [
            'id' => 'result-1', 'task_id' => 'task-1', 'output' => ['duration_minutes' => 60], 'open_points' => [],
        ];
        $evidence = [
            [
                'document_id' => 'primary-1', 'source_ref' => 'planning', 'version' => '2',
                'page' => 3, 'quote' => 'Het teamoverleg duurt normaal 30 minuten.',
            ],
            [
                'document_id' => 'appendix-1', 'source_ref' => 'addendum', 'version' => '4',
                'page' => 1, 'quote' => 'Voor het overleg van donderdag is 60 minuten gereserveerd.',
            ],
        ];
        $artifacts = [['id' => 'artifact-1', 'name' => 'proof.txt']];
        $http = (new Factory)->preventStrayRequests()->fake([
            'https://test.example/api/v1/results/result-1' => Factory::response(['data' => $data + [
                'evidence' => $evidence, 'artifacts' => $artifacts,
            ]]),
            'https://test.example/api/v1/results/result-2' => Factory::response(['data' => array_replace($data, ['id' => 'result-2'])]),
        ]);
        $client = new Client($http, 'https://test.example', 'test-key');

        $result = $client->result('result-1', new DecisionProof('cGF5bG9hZA==', 'c2lnbmF0dXJl'));
        self::assertSame(['duration_minutes' => 60], $result->output);
        self::assertSame($evidence, $result->evidence);
        self::assertSame($artifacts, $result->artifacts);
        $resultWithoutReferences = $client->result('result-2');
        self::assertSame([], $resultWithoutReferences->evidence);
        self::assertSame([], $resultWithoutReferences->artifacts);
    }

    public function test_protected_artifact_routes_forward_the_result_proof_and_stream_the_body(): void
    {
        $proof = new DecisionProof('cmVzdWx0LXByb29m', 'c2lnbmF0dXJl');
        $artifact = ['id' => 'artifact-1', 'task_id' => 'task-1', 'name' => 'evidence.txt'];
        $bytes = "proof\0bytes";
        $http = (new Factory)->preventStrayRequests()->fake(function (Request $request) use ($proof, $artifact, $bytes) {
            if ($request->header('X-Hofmatic-Person-Proof') !== [$proof->header()]) {
                return Factory::response(['error' => ['code' => 'person_proof_required']], 403);
            }

            return match ($request->url()) {
                'https://test.example/api/v1/artifacts?task_id=task-1&limit=2' => Factory::response(['data' => [$artifact]]),
                'https://test.example/api/v1/artifacts/artifact-1' => Factory::response(['data' => $artifact]),
                'https://test.example/api/v1/artifacts/artifact-1/content' => Factory::response($bytes),
                default => self::fail('Unexpected artifact route.'),
            };
        });
        $client = new Client($http, 'https://test.example', 'test-key');

        try {
            $client->downloadArtifact('artifact-1');
            self::fail('Expected the protected artifact request to be denied.');
        } catch (ApiException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('person_proof_required', $error->errorCode);
        }

        self::assertSame([$artifact], $client->artifacts('task-1', $proof, ['limit' => 2]));
        self::assertSame($artifact, $client->artifact('artifact-1', $proof));
        $stream = $client->downloadArtifact('artifact-1', $proof);
        self::assertSame($bytes, $stream->getContents());
        $stream->close();
        $http->assertSentCount(4);
    }

    #[DataProvider('unsafePaths')]
    public function test_rejects_non_api_paths_before_contacting_the_server(string $path): void
    {
        $http = (new Factory)->fake();
        $client = new Client($http, 'https://test.example', 'test-key');

        try {
            $client->get($path);
            self::fail('Expected an invalid path.');
        } catch (InvalidArgumentException) {
            $http->assertNothingSent();
        }
    }

    public static function unsafePaths(): iterable
    {
        foreach (['https://other.invalid/context', '//other.invalid/context', 'api/v1/context', 'tasks/../context', 'tasks/%2e%2e', "context\n"] as $path) {
            yield [$path];
        }
    }

    public function test_invalid_success_envelope_fails_closed(): void
    {
        $http = (new Factory)->fake(fn () => Factory::response(['unexpected' => []]));
        $client = new Client($http, 'https://test.example', 'test-key');

        $this->expectException(ProtocolException::class);
        $client->get('context');
    }
}
