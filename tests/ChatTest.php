<?php

declare(strict_types=1);

use Hofmatic\AI\Chat\ChatPermissions;
use Hofmatic\AI\Chat\ChatDriver;
use Hofmatic\AI\Chat\AttachmentTool;
use Hofmatic\AI\Chat\ChatBinding;
use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\HofmaticAIServiceProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ChatActor extends GenericUser
{
    public function hofmaticChat(): ChatPermissions
    {
        return ChatPermissions::make()->chat($this->read)->viewBalance($this->balance)->scope($this->team)
            ->allow('decide', $this->decide ?? false)->allow('upload', $this->upload ?? false);
    }
}

final class ChatTest extends TestCase
{
    private Application $app;
    private Factory $http;
    private ChatActor $user;
    private string $views;

    protected function setUp(): void
    {
        $app = $this->app = new class(dirname(__DIR__)) extends Application {
            public function getNamespace(): string { return 'App\\'; }
        };
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->views = sys_get_temp_dir().'/hofmatic-chat-'.Str::uuid();
        mkdir($this->views);
        $app->instance('config', new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en', 'key' => Str::random(32), 'cipher' => 'AES-256-CBC'],
            'view' => ['paths' => [], 'compiled' => $this->views],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'session' => ['driver' => 'array', 'lifetime' => 60, 'path' => '/', 'domain' => null, 'secure' => true],
            'auth' => ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],
                'providers' => ['users' => ['driver' => 'eloquent', 'model' => ChatActor::class]]],
            'hofmatic-ai' => ['url' => 'https://test.example', 'key' => 'not-in-the-browser', 'chat_enabled' => true],
        ]));
        $app->instance('request', Request::create('https://app.test'));
        foreach ([
            Illuminate\Hashing\HashServiceProvider::class, Illuminate\Cookie\CookieServiceProvider::class,
            Illuminate\Foundation\Providers\FoundationServiceProvider::class,
            Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\Encryption\EncryptionServiceProvider::class,
            Illuminate\Session\SessionServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class,
            Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Validation\ValidationServiceProvider::class,
            Illuminate\View\ViewServiceProvider::class, Illuminate\Auth\AuthServiceProvider::class,
            HofmaticAIServiceProvider::class,
        ] as $provider) {
            $app->register($provider);
        }
        $app->instance(Factory::class, $this->http = (new Factory)->preventStrayRequests());
        $app['router']->middlewareGroup('web', []);
        $app['router']->aliasMiddleware('auth', Illuminate\Auth\Middleware\Authenticate::class);
        $app->boot();
        $app['router']->getRoutes()->refreshNameLookups();
        $this->user = new ChatActor(['id' => 1, 'read' => true, 'balance' => false, 'team' => 3]);
        $app['auth']->guard()->setUser($this->user);
    }

    protected function tearDown(): void
    {
        (new Illuminate\Filesystem\Filesystem)->deleteDirectory($this->views);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        $this->app->flush();
    }

    private function call(array $fields = []): mixed
    {
        $files = array_intersect_key($fields, ['files' => true]);
        $request = Request::create('https://app.test/hofmatic-ai'.($fields ? '/command' : ''), $fields ? 'POST' : 'GET',
            array_diff_key($fields, $files), [], $files);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);
        try {
            $response = $this->app['router']->dispatch($request);
        } catch (HttpExceptionInterface $error) {
            return $error->getStatusCode();
        }
        if ($response->getStatusCode() >= 400) {
            return $response->getStatusCode();
        }
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        return $fields ? $response->getData(true) : $response->getContent();
    }

    public function test_page_and_embedded_chat_use_auth_and_separate_balance_rights(): void
    {
        $html = $this->call();
        self::assertStringContainsString('data-hofmatic-chat="page"', $html);
        self::assertStringContainsString('/hofmatic-ai/assets/chat.js', $html);
        self::assertStringNotContainsString('not-in-the-browser', $html);
        self::assertStringContainsString('data-hofmatic-chat="sidebar"', Illuminate\Support\Facades\Blade::render('<x-hofmatic-ai::sidebar />'));
        self::assertFalse($this->call(['action' => 'open'])['permissions']['balance']);
        self::assertSame(403, $this->call(['action' => 'balance']));
        $this->http->assertNothingSent();
        $this->http->fake(['*/ai-balance' => Factory::response(['data' => ['week_remaining_percent' => 63, 'extra_tokens' => 4]])]);
        $this->user->balance = true;
        self::assertEquals(63, $this->call(['action' => 'balance'])['percentage']);
        $this->user->read = false;
        self::assertSame(403, $this->call());
        self::assertSame(403, $this->call(['action' => 'balance']));
        self::assertSame(403, $this->call(['action' => 'open']));
        $this->http->assertSentCount(1);
        $this->app['auth']->guard()->forgetUser();
        $this->expectException(Illuminate\Auth\AuthenticationException::class);
        $this->call();
    }

    public function test_interactive_chat_explains_required_registration_without_sending_the_question(): void
    {
        $this->user->decide = true;
        $this->user->upload = true;
        $request = Request::create('https://app.test/hofmatic-ai/command', 'POST', [
            'action' => 'send', 'message' => 'Lokale vraag', 'request_id' => (string) Str::uuid(),
        ]);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);
        $response = $this->app['router']->dispatch($request);
        self::assertSame(428, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('php artisan hofmatic-ai:setup', $response->getData(true)['message']);
        self::assertStringNotContainsString('not-in-the-browser', $response->getContent());
        $this->http->assertNothingSent();
    }

    public function test_host_decisions_require_a_current_permission_and_the_exact_revision(): void
    {
        $driver = new class implements ChatDriver {
            public array $commands = [];

            public function handle(Illuminate\Contracts\Auth\Authenticatable $user, ChatPermissions $access, array $command): array
            {
                abort_unless($access->workspace() === '3' && $user->getAuthIdentifier() === 1, 403);
                abort_if($command['action'] === 'decide' && $command['revision'] !== 5, 409);
                $this->commands[] = $command;

                return ['history' => [], 'thread' => null];
            }
        };
        $this->app->instance(ChatDriver::class, $driver);
        $input = ['action' => 'decide', 'id' => (string) Str::uuid(), 'revision' => '5', 'decision' => 'accept',
            'request_id' => (string) Str::uuid(), 'selection' => ['a', 'c']];
        self::assertSame(403, $this->call($input));
        self::assertSame([], $driver->commands);
        $this->user->decide = true;
        $this->user->upload = true;
        self::assertSame(409, $this->call(['revision' => 4] + $input));
        self::assertSame(['balance' => false, 'upload' => true, 'decide' => true], $this->call($input)['permissions']);
        self::assertSame(['a', 'c'], $driver->commands[0]['selection']);
        $this->user->decide = false;
        self::assertSame(403, $this->call($input));
        self::assertCount(1, $driver->commands);
        $this->http->assertNothingSent();
    }

    public function test_workbook_attachments_follow_sheet_boundaries_and_keep_formulas_literal(): void
    {
        if (! class_exists(PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
            self::markTestSkipped('The optional workbook reader is not installed.');
        }
        $book = new PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->setTitle('Start')->setCellValue('A1', 'Eerste')->setCellValue('A51', '=1+2');
        $book->createSheet()->setTitle('Vervolg')->setCellValue('A1', 'Laatste');
        $path = tempnam(sys_get_temp_dir(), 'sdk-xlsx-');
        try {
            $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $writer->save($path);
            $bytes = file_get_contents($path);
        } finally {
            unlink($path);
            $book->disconnectWorksheets();
        }
        $first = Hofmatic\AI\Chat\AttachmentContent::workbookPage($bytes, 1);
        self::assertSame(['A1' => 'Eerste'], json_decode($first['text'], true));
        $second = Hofmatic\AI\Chat\AttachmentContent::workbookPage($bytes, $first['next_page']);
        self::assertSame(['A51' => '=1+2'], json_decode($second['text'], true));
        $last = Hofmatic\AI\Chat\AttachmentContent::workbookPage($bytes, $second['next_page']);
        self::assertSame('Vervolg', $last['sheet']);
        self::assertSame(['A1' => 'Laatste'], json_decode($last['text'], true));
        self::assertNull($last['next_page']);
    }

    public function test_registered_attachment_is_bound_to_the_actual_user_and_expires(): void
    {
        $this->user->decide = true;
        $file = Illuminate\Http\UploadedFile::fake()->createWithContent('notes.txt', 'A private note');
        self::assertSame(403, $this->call(['action' => 'send', 'request_id' => (string) Str::uuid(), 'message' => 'Read', 'files' => [$file]]));
        $this->user->upload = true;
        $access = $this->user->hofmaticChat();
        $registry = app(ToolRegistry::class);
        $tool = $registry->find(AttachmentTool::NAME, '1');
        self::assertTrue($this->call(['action' => 'open'])['permissions']['upload']);
        $files = AttachmentTool::store('sdk-chat-a', [$file]);
        $thread = ['task' => 'task1', 'subject' => 'sdk-chat-a', 'conversation' => 'conversation', 'reference' => 'sdk-turn-a',
            'tools' => [AttachmentTool::NAME => '1'], 'files' => $files];
        ChatBinding::bind($this->user, $access, $thread);
        $call = new ToolCall('call', 'task1', 'sdk-turn-a', 'sdk-chat-a', AttachmentTool::NAME, '1', 'claim',
            ['document' => array_key_first($files), 'page' => 1], new DateTimeImmutable('+2 days'), 'conversation');
        self::assertSame('A private note', $tool->execute($call)['text']);
        $this->user->team = 9;
        self::assertFalse($tool->authorize($call));
        $this->user->team = 3;
        $this->user->upload = false;
        self::assertFalse($tool->authorize($call));
        $this->user->upload = true;
        $thread['files'][array_key_first($files)]['expires'] = time() - 1;
        ChatBinding::bind($this->user, $access, $thread);
        self::assertFalse($tool->authorize($call));
        $this->http->assertNothingSent();
    }

    public function test_standard_chat_offers_new_tools_and_requires_an_exact_current_personal_decision(): void
    {
        foreach (['organization_ref', 'issuer', 'instance_id', 'environment', 'connection_id', 'worker_key'] as $name) {
            config(['hofmatic-ai.'.$name => 'example']);
        }
        config(['hofmatic-ai.approval_private_key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))]);
        $this->user->decide = true;
        $registry = app(ToolRegistry::class);
        $change = new class implements LocalTool {
            public int $calls = 0;
            public bool $enabled = true;
            public function definition(): ToolDefinition
            {
                return new ToolDefinition('move_slot', 'Verplaats afspraak', '2', ['type' => 'object'], 'write');
            }
            public function authorize(ToolCall $call): bool
            {
                return $this->enabled && $call->arguments === ['slot' => '09:00'];
            }
            public function execute(ToolCall $call): array
            {
                $this->calls++;
                return ['ok' => true];
            }
        };
        $registry->register($change);
        $registry->register(new class implements LocalTool {
            public function definition(): ToolDefinition
            {
                return new ToolDefinition('availability', 'Toon beschikbare tijden', '4', ['type' => 'object'], 'read');
            }
            public function authorize(ToolCall $call): bool { return true; }
            public function execute(ToolCall $call): array { return []; }
        });
        $task = [];
        $this->http->fake(function ($request) use (&$task) {
            $path = basename($request->url());
            if ($path === 'agents') {
                self::assertStringContainsString('move_slot', $request['instructions']);
                self::assertSame(['availability'], $request['tools']);
                return Factory::response(['data' => ['id' => 'profile']]);
            }
            if ($path === 'toolsets') {
                self::assertSame(['availability'], array_column($request['tools'], 'name'));
                return Factory::response(['data' => ['id' => 'set']]);
            }
            if ($path === 'tasks') {
                self::assertTrue($request['context']['interactive']);
                self::assertSame('1', $request['context']['reviewer_ref']);
                $task = ['id' => 'job', 'reference' => $request['reference'], 'subject_ref' => $request['subject_ref'],
                    'conversation_id' => 'conv', 'created_at' => now()->toAtomString(), 'updated_at' => now()->toAtomString()];
                return Factory::response(['data' => $task + ['status' => 'queued']]);
            }
            if ($path === 'steer') {
                $claims = json_decode(base64_decode($request['proof']['payload']), true);
                self::assertSame('accept', $claims['receipt']['choice']);
                return Factory::response(['data' => $task + ['status' => 'queued']]);
            }
            self::assertSame('job', $path);
            return Factory::response(['data' => $task + ['status' => 'waiting_for_input', 'actions' => ['steer', 'cancel'],
                'snapshot' => ['approvals' => [], 'progress' => ['revision' => 2, 'binding' => str_repeat('b', 64),
                    'prompt' => ['message' => 'Verplaatsen?', 'proposal' => ['tool' => 'move_slot', 'arguments' => ['slot' => '09:00']]]]]]]);
        });
        $start = $this->call(['action' => 'send', 'message' => 'Verplaats afspraak', 'request_id' => (string) Str::uuid()]);
        $thread = $this->call(['action' => 'refresh', 'id' => $start['thread']['id']])['thread'];
        self::assertStringContainsString('09:00', $thread['decision']['changes'][0]['after']);
        $accept = ['action' => 'decide', 'id' => $thread['id'], 'revision' => $thread['revision'], 'request_id' => (string) Str::uuid(), 'decision' => 'accept'];
        self::assertSame(409, $this->call(['revision' => 1] + $accept));
        $this->user->decide = false;
        self::assertSame(403, $this->call($accept));
        $this->user->decide = true;
        $change->enabled = false;
        self::assertSame(409, $this->call($accept));
        self::assertSame(0, $change->calls);
        $change->enabled = true;
        self::assertSame('queued', $this->call($accept)['thread']['status']);
        self::assertSame(409, $this->call($accept));
        self::assertSame(1, $change->calls);
    }

    public function test_managed_chat_can_resume_the_same_conversation_after_primary_key_rotation(): void
    {
        config(['database.default' => 'test', 'database.connections.test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $this->app->register(Illuminate\Database\DatabaseServiceProvider::class)->boot();
        (require __DIR__.'/../database/migrations/2026_12_26_000000_create_hofmatic_ai_registrations_table.php')->up();
        $registration = strtolower((string) Str::ulid());
        $task = null;
        $this->http->fake(function ($request) use (&$task, $registration) {
            self::assertSame(['Bearer '.config('hofmatic-ai.key')], $request->header('Authorization'));
            if (str_ends_with($request->url(), '/context')) {
                return Factory::response(['data' => ['instance_id' => 'instance', 'environment' => 'test', 'connection_id' => 'connection']]);
            }
            if (str_ends_with($request->url(), '/worker-registrations')) {
                return Factory::response(['data' => ['id' => $registration, 'status' => 'active',
                    'fingerprint' => hash('sha256', base64_decode($request['public_key'])), 'issuer' => 'issuer', 'organization_ref' => 'org']]);
            }
            if (str_ends_with($request->url(), '/tasks')) {
                $task = ['id' => 'remote', 'reference' => $request['reference'], 'subject_ref' => $request['subject_ref'],
                    'conversation_id' => 'thread', 'created_at' => now()->toAtomString(), 'updated_at' => now()->toAtomString()];

                return Factory::response(['data' => $task + ['status' => 'paused_budget', 'actions' => ['resume']]]);
            }
            self::assertStringEndsWith('/tasks/remote/resume', $request->url());

            return Factory::response(['data' => $task + ['status' => 'queued']]);
        });
        app(Hofmatic\AI\Registration\RegistrationManager::class)->setup();
        $thread = $this->call(['action' => 'send', 'request_id' => (string) Str::uuid(), 'message' => 'Hallo'])['thread'];
        config(['hofmatic-ai.key' => 'rotated']);
        $this->app->forgetInstance(Hofmatic\AI\Client::class);
        $this->app->forgetInstance(Hofmatic\AI\Registration\RegistrationManager::class);
        self::assertSame(428, $this->call(['action' => 'open', 'id' => $thread['id']]));
        app(Hofmatic\AI\Registration\RegistrationManager::class)->setup();
        $resumed = $this->call(['action' => 'resume', 'id' => $thread['id'], 'revision' => $thread['revision'],
            'request_id' => (string) Str::uuid()])['thread'];
        self::assertSame('queued', $resumed['status']);
        self::assertSame($thread['messages'], $resumed['messages']);
    }

    public function test_task_actions_follow_the_current_task_and_revision(): void
    {
        $task = null;
        $this->http->fake(function ($request) use (&$task) {
            if (str_ends_with($request->url(), '/tasks')) {
                $task = ['id' => 'remote', 'reference' => $request['reference'], 'subject_ref' => $request['subject_ref'],
                    'conversation_id' => 'thread', 'created_at' => now()->toAtomString(), 'updated_at' => now()->toAtomString()];

                return Factory::response(['data' => $task + ['status' => 'paused_budget', 'actions' => ['resume', 'cancel']]]);
            }
            if (str_ends_with($request->url(), '/tasks/remote/resume')) {
                return Factory::response(['data' => $task + ['status' => 'queued', 'actions' => ['cancel']]]);
            }
            self::assertStringEndsWith('/tasks/remote/cancel', $request->url());

            return Factory::response(['data' => $task + ['status' => 'cancelled']]);
        });
        $first = $this->call(['action' => 'send', 'request_id' => (string) Str::uuid(), 'message' => 'Hallo'])['thread'];
        $args = ['id' => $first['id'], 'revision' => $first['revision'], 'request_id' => (string) Str::uuid()];
        self::assertSame(409, $this->call(['action' => 'resume', 'revision' => 0] + $args));
        self::assertSame(['cancel'], $this->call(['action' => 'resume'] + $args)['thread']['actions']);
        self::assertSame(409, $this->call(['action' => 'resume'] + $args));
        $args['request_id'] = (string) Str::uuid();
        self::assertSame('cancelled', $this->call(['action' => 'cancel'] + $args)['thread']['status']);
        $this->http->assertSentCount(3);
    }

    public function test_send_refresh_retry_and_continuation_are_bound_to_the_actor_and_scope(): void
    {
        $task = null;
        $this->http->fake(function ($request) use (&$task) {
            if (str_ends_with($request->url(), '/tasks')) {
                self::assertSame($task ? 'thread' : null, $request['conversation_id'] ?? null);
                $task = ['id' => 'remote', 'reference' => $request['reference'], 'subject_ref' => $request['subject_ref'],
                    'conversation_id' => 'thread', 'created_at' => now()->toAtomString(), 'updated_at' => now()->toAtomString()];
                return Factory::response(['data' => $task + ['status' => 'queued']]);
            }
            if (str_ends_with($request->url(), '/tasks/remote')) {
                return Factory::response(['data' => $task + ['status' => 'completed', 'result_id' => 'answer']]);
            }
            self::assertStringEndsWith('/results/answer', $request->url());
            return Factory::response(['data' => ['id' => 'answer', 'task_id' => 'remote', 'output' => ['message' => 'Hallo!'], 'open_points' => []]]);
        });
        $input = ['action' => 'send', 'request_id' => (string) Str::uuid(), 'message' => 'Hoi', 'conversation_id' => 'untrusted'];
        $first = $this->call($input)['thread'];
        self::assertSame('queued', $first['status']);
        self::assertSame($first, $this->call($input)['thread']);
        self::assertSame(409, $this->call(['message' => 'Een andere vraag'] + $input));
        $this->http->assertSentCount(1);
        $id = $first['id'];
        $read = ['action' => 'open', 'id' => $id];
        $this->user->id = 2;
        self::assertSame(404, $this->call($read));
        $this->user->id = 1;
        $this->user->team = 4;
        self::assertSame(404, $this->call($read));
        $this->user->team = 3;
        $answer = $this->call(['action' => 'refresh', 'id' => $id])['thread'];
        self::assertSame('Hallo!', $answer['messages'][1]['text']);
        self::assertSame($answer, $this->call($read)['thread']);
        $next = $this->call(['action' => 'send', 'message' => 'En verder?', 'id' => $id, 'revision' => 1, 'request_id' => (string) Str::uuid()]);
        self::assertCount(3, $next['thread']['messages']);
        $this->http->assertSentCount(4);
    }
}
