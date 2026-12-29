<?php

declare(strict_types=1);

use Hofmatic\AI\Chat\PersonalChannel;
use Hofmatic\AI\Client;
use Hofmatic\AI\Console\Setup;
use Hofmatic\AI\Exceptions\ProtocolException;
use Hofmatic\AI\Exceptions\TransportException;
use Hofmatic\AI\HofmaticAIServiceProvider;
use Hofmatic\AI\Registration\RegistrationManager;
use Hofmatic\AI\Registration\RegistrationRequired;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Encryption\EncryptionServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class RegistrationTest extends TestCase
{
    private Application $app;
    private Factory $http;
    private RegistrationManager $manager;
    private string $state = 'pending';
    private string $registration;
    private string $primary = 'primary-test-key';
    private array $keys = [];
    private array $nonces = [];
    private int $tokens = 0;
    private int $ttl = 300;
    private int $tokenStatus = 200;
    private ?Closure $duringSetup = null;

    protected function setUp(): void
    {
        if (! extension_loaded('sodium')) {
            self::markTestSkipped('Sodium is required for registration.');
        }
        Carbon::setTestNow(now());
        $this->registration = strtolower((string) Str::ulid());
        $app = $this->app = new Application(dirname(__DIR__));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('config', new Repository([
            'app' => ['key' => Str::random(32), 'cipher' => 'AES-256-CBC'],
            'database' => ['default' => 'test', 'connections' => ['test' => ['driver' => 'sqlite', 'database' => ':memory:']]],
            'hofmatic-ai' => ['url' => 'https://test.example', 'key' => $this->primary],
        ]));
        $app->register(DatabaseServiceProvider::class)->boot();
        $app->register(EncryptionServiceProvider::class);
        (new HofmaticAIServiceProvider($app))->register();
        $app->instance(Factory::class, $this->http = (new Factory)->preventStrayRequests()->fake($this->respond(...)));
        (require __DIR__.'/../database/migrations/2026_12_26_000000_create_hofmatic_ai_registrations_table.php')->up();
        $this->manager = app(RegistrationManager::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        $this->app->flush();
    }

    private function respond(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/api/v1/tool-calls') {
            self::assertSame(['Bearer temporary-'.$this->tokens], $request->header('Authorization'));

            return Factory::response(['data' => []]);
        }
        self::assertSame(['Bearer '.$this->primary], $request->header('Authorization'));
        if ($path === '/api/v1/context') {
            return Factory::response(['data' => [
                'instance_id' => 'install', 'connection_id' => 'connection', 'environment' => 'test',
                'abilities' => ['tasks:read'], 'product_key' => 'hofmatic-ai',
            ]]);
        }
        $register = $path === '/api/v1/worker-registrations';
        self::assertSame('POST', $request->method());
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $request['nonce']);
        self::assertNotContains($request['nonce'], $this->nonces);
        $this->nonces[] = $request['nonce'];
        if ($register) {
            $this->keys[] = $request['public_key'];
            self::assertSame(['public_key', 'name', 'timestamp', 'nonce', 'signature'], array_keys($request->data()));
        } else {
            self::assertSame('/api/v1/worker-registrations/'.$this->registration.'/token', $path);
            self::assertSame(['timestamp', 'nonce', 'signature'], array_keys($request->data()));
        }
        $public = base64_decode(end($this->keys), true);
        $message = implode("\n", ['hofmatic-worker-v1', $register ? 'register' : 'token', 'install', 'connection', 'test',
            $register ? $request['public_key'] : $this->registration, $register ? $request['name'] : '', $request['timestamp'], $request['nonce']]);
        self::assertTrue(sodium_crypto_sign_verify_detached(base64_decode($request['signature']), $message, $public));
        if ($this->state === 'offline') {
            return Factory::failedConnection()($request);
        }
        if ($register) {
            $state = $this->state;
            if ($callback = $this->duringSetup) {
                $this->duringSetup = null;
                $callback();
            }
            return Factory::response(['data' => [
                'id' => $this->registration, 'status' => $state, 'fingerprint' => hash('sha256', $public),
                'organization_ref' => 'test-organization', 'issuer' => 'test-issuer', 'expires_at' => null,
            ]]);
        }

        return Factory::response(['data' => [
            'token' => 'temporary-'.++$this->tokens, 'expires_at' => now()->utc()->addSeconds($this->ttl)->toISOString(),
        ]], $this->tokenStatus);
    }

    private function restart(): RegistrationManager
    {
        $this->app->forgetInstance(Client::class);
        $this->app->forgetInstance(RegistrationManager::class);

        return $this->manager = app(RegistrationManager::class);
    }

    public function test_command_persists_identity_and_a_long_running_worker_renews_without_a_static_key(): void
    {
        $command = new Setup;
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute(['--name' => 'Laravel test']));
        self::assertStringContainsString('Laravel test', $tester->getDisplay());
        self::assertStringContainsString(substr(hash('sha256', base64_decode($this->keys[0])), 0, 16), $tester->getDisplay());
        self::assertStringNotContainsString($this->keys[0], $tester->getDisplay());
        self::assertStringNotContainsString($this->primary, $tester->getDisplay());
        self::assertFalse($this->manager->ready());
        $this->state = 'active';
        $this->restart()->setup();
        self::assertSame($this->keys[0], $this->keys[1]);
        self::assertTrue($this->manager->ready());
        self::assertSame('test-organization', $this->manager->identity()['organization_ref']);
        $this->http->assertSentCount(4);
        $proof = PersonalChannel::proof(new GenericUser(['id' => 42]), 'read_progress', 'task')->toArray()['proof'];
        $payload = base64_decode($proof['payload']);
        self::assertTrue(sodium_crypto_sign_verify_detached(base64_decode($proof['signature']), $payload, base64_decode($this->keys[0])));
        self::assertSame('test-issuer', json_decode($payload, true)['issuer']);
        self::assertNull(config('hofmatic-ai.approval_private_key'));
        $worker = app(Worker::class);
        $worker->runOnce();
        $worker->runOnce();
        self::assertSame(1, $this->tokens);
        Carbon::setTestNow(now()->addSeconds(275));
        $worker->runOnce();
        self::assertSame(2, $this->tokens);
        $row = json_encode(DB::table('hofmatic_ai_registrations')->sole());
        foreach ([$this->primary, $this->manager->privateKey(), 'test-issuer', 'test-organization', 'temporary-2'] as $value) {
            self::assertStringNotContainsString($value, $row);
        }
        $this->state = 'revoked';
        $this->manager->setup();
        config(['hofmatic-ai.worker_key' => 'legacy-worker']);
        $this->expectException(RegistrationRequired::class);
        $worker->runOnce();
    }

    public function test_interruption_rotation_and_explicit_reset_keep_the_intended_scope(): void
    {
        $this->state = 'offline';
        try {
            $this->manager->setup();
            self::fail('Transport error required');
        } catch (TransportException) {
            self::assertCount(1, $this->keys);
            self::assertSame('blocked', $this->manager->status());
        }
        $this->state = 'active';
        $this->restart()->setup();
        $original = $this->manager->privateKey();
        self::assertSame($this->keys[0], $this->keys[1]);
        config(['hofmatic-ai.url' => 'https://other.example']);
        self::assertSame('mismatch', $this->manager->status());
        config(['hofmatic-ai.url' => 'https://test.example', 'hofmatic-ai.key' => $this->primary = 'rotated-key']);
        self::assertFalse($this->manager->ready());
        $this->restart()->setup();
        self::assertSame($original, $this->manager->privateKey());
        self::assertSame(1, DB::table('hofmatic_ai_registrations')->count());
        try {
            $this->manager->setup(reset: true);
            self::fail('Active registration must not be reset');
        } catch (RegistrationRequired) {
            self::assertTrue($this->manager->ready());
        }
        foreach (['denied', 'revoked', 'expired'] as $status) {
            $this->state = $status;
            $this->manager->setup();
            self::assertSame($status, $this->manager->status());
            self::assertFalse($this->manager->ready());
        }
        $this->state = 'active';
        try {
            $this->manager->setup(reset: true);
            self::fail('Reset needs current confirmation of the terminal state');
        } catch (RegistrationRequired) {
            self::assertSame($this->keys[0], end($this->keys));
        }
        $this->state = 'expired';
        $this->duringSetup = function () {
            $this->state = 'pending';
        };
        $this->manager->setup(reset: true);
        self::assertNotSame($this->keys[0], end($this->keys));
        config(['hofmatic-ai.approval_private_key' => $original]);
        $this->expectException(RegistrationRequired::class);
        $this->manager->privateKey();
    }

    public function test_late_setup_response_cannot_overwrite_a_newer_successful_credential_rotation(): void
    {
        $this->state = 'active';
        $this->manager->setup();
        $this->duringSetup = function () {
            config(['hofmatic-ai.key' => $this->primary = 'rotated-key']);
            $this->restart()->setup();
        };
        try {
            $this->manager->setup();
            self::fail('Old credential must not overwrite new setup');
        } catch (RegistrationRequired) {
            self::assertTrue($this->manager->ready());
            self::assertSame('temporary-1', $this->manager->workerToken());
        }
    }

    public function test_invalid_token_lifetime_and_refused_exchange_never_use_a_legacy_worker(): void
    {
        $this->state = 'active';
        $this->manager->setup();
        config(['hofmatic-ai.worker_key' => 'manual']);
        $this->ttl = 301;
        try {
            $this->manager->workerToken();
            self::fail('Overlong token');
        } catch (ProtocolException) {
            self::assertNull(DB::table('hofmatic_ai_registrations')->value('worker_token'));
        }
        $this->ttl = 300;
        foreach ([403, 401, 404, 410] as $status) {
            $this->tokenStatus = $status;
            try {
                $this->manager->workerToken();
                self::fail('Forbidden');
            } catch (RegistrationRequired) {
                self::assertFalse($this->manager->ready());
                self::assertSame('blocked', $this->manager->status());
            }
            try {
                $this->manager->setup(reset: true);
                self::fail('No reset for a temporarily blocked registration');
            } catch (RegistrationRequired) {
                self::assertSame('blocked', $this->manager->status());
            }
            $this->manager->setup();
            self::assertSame($this->keys[0], end($this->keys));
            self::assertTrue($this->manager->ready());
        }
        $this->tokenStatus = 200;
        self::assertSame('temporary-6', $this->manager->workerToken());
    }
}
