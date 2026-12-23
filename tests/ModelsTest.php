<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\HofmaticAIServiceProvider;
use Hofmatic\AI\Models\AiAction;
use Hofmatic\AI\Models\AiModel;
use Hofmatic\AI\Models\HasHofmaticAI;
use Hofmatic\AI\Models\ModelChanges;
use Hofmatic\AI\Models\ModelRegistry;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\Tools\ToolRejected;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Auth\Access\Gate;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\ValidationServiceProvider;
use PHPUnit\Framework\TestCase;

final class ExampleProject extends Model
{
    use HasHofmaticAI;

    public $timestamps = false;
    protected $fillable = ['title'];
    protected $hidden = ['internal'];
    protected $casts = ['parent_id' => 'integer'];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function setTitleAttribute(string $title): void
    {
        $this->attributes['title'] = trim($title);
    }

    #[AiAction('Change the selected record')]
    public function wrongRecord(): self
    {
        return self::findOrFail(2);
    }

    public function hofmaticAI(): AiModel
    {
        $rules = ['title' => 'required|string|min:2|max:50'];

        return AiModel::make()->fields(['id', 'title', 'parent_id'])
            ->searchable(['title'])->filterable(['parent_id'])->sortable(['title'])
            ->relations(['children'])
            ->scope(fn ($query, $actor) => $actor->leading_or
                ? $query->orWhere('team', $actor->team)
                : $query->where('team', $actor->team))
            ->creatable($rules, fn ($actor) => ['team' => $actor->team])
            ->updatable($rules);
    }

    #[AiAction('Make a copy', createsRecord: true)]
    public function copyDraft(): self
    {
        $copy = $this->replicate();
        $copy->title .= ' copy';
        $copy->save();

        return $copy;
    }
}

final class ExamplePolicy
{
    public function wrongRecord(User $actor, ExampleProject $project): bool
    {
        return $actor->write;
    }

    public function viewAny(User $actor): bool
    {
        return $actor->read;
    }

    public function view(User $actor, ExampleProject $project): bool
    {
        return $actor->team === $project->team && $project->title !== 'Blocked';
    }

    public function update(User $actor, ExampleProject $project): bool
    {
        return $actor->write;
    }

    public function create(User $actor): bool
    {
        return $actor->write;
    }

    public function copyDraft(User $actor, ExampleProject $project): bool
    {
        return $actor->copy;
    }
}

final class ModelsTest extends TestCase
{
    private ModelRegistry $models;
    private User $actor;
    private ModelChanges $changes;
    private array $allowed = ['project' => ['update', 'create', 'copyDraft']];

    protected function setUp(): void
    {
        $app = new Application(dirname(__DIR__));
        $app->instance('config', new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'test', 'connections' => ['test' => ['driver' => 'sqlite', 'database' => ':memory:']]],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('files', new Illuminate\Filesystem\Filesystem);
        $app->register(DatabaseServiceProvider::class)->boot();
        $app->register(TranslationServiceProvider::class);
        $app->register(ValidationServiceProvider::class);
        $app->register(HofmaticAIServiceProvider::class);
        $gate = new Gate($app, fn () => null);
        $app->instance(GateContract::class, $gate);
        $gate->policy(ExampleProject::class, ExamplePolicy::class);
        Schema::create('example_projects', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->integer('parent_id')->nullable();
            $table->integer('team');
            $table->string('internal')->default('private');
        });
        (require dirname(__DIR__).'/database/migrations/create_hofmatic_ai_proposals_table.php.stub')->up();
        $this->actor = (new User)->forceFill(['id' => 7, 'team' => 1, 'read' => true, 'write' => true, 'copy' => true]);
        ExampleProject::registerHofmaticAI('project');
        $this->models = app(ModelRegistry::class);
        $this->changes = app(ModelChanges::class);
        foreach (['Blue', 'Alpha', 'Hidden'] as $i => $title) {
            ExampleProject::forceCreate(['title' => $title, 'team' => $i === 2 ? 2 : 1, 'parent_id' => $i ? 1 : null]);
        }
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Application::setInstance(null);
    }

    public function test_standard_chat_discovers_registered_models_and_applies_policies_before_proposing(): void
    {
        $catalog = app(ToolRegistry::class)->definitions($this->actor);
        self::assertArrayHasKey('project_list', $catalog);
        self::assertArrayHasKey('project_get', $catalog);
        $access = Hofmatic\AI\Chat\ChatPermissions::make()->chat(true)->allow('decide', true)->scope(1);
        $thread = ['task' => 'example', 'models' => $this->models->operations($this->actor)];
        self::assertContains('create', $thread['models']['project']);
        self::assertContains('copyDraft', $thread['models']['project']);
        $proposal = ['changes' => [['model' => 'project', 'action' => 'update', 'id' => 1, 'values' => ['title' => 'Nieuw']]]];
        $service = app(Hofmatic\AI\Chat\ChatProposals::class);
        $service->preview($this->actor, $access, $thread, $proposal);
        self::assertStringContainsString('Nieuw', $thread['decision']['changes'][0]['after']);
        self::assertSame('Blue', ExampleProject::findOrFail(1)->title);
        $this->actor->write = false;
        $this->rejected(fn () => $service->preview($this->actor, $access, $thread, $proposal));
        $this->actor->read = false;
        self::assertSame([], app(ToolRegistry::class)->definitions($this->actor));
        self::assertSame([], $this->models->operations($this->actor));
    }

    private function rejected(Closure $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected operation to be refused.');
        } catch (ToolRejected|ValidationException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_bounded_projection_search_relationship_policies_and_scope(): void
    {
        $resource = $this->models->resource('project');
        $page = $resource->listing($this->actor, ['sort' => 'title']);
        self::assertSame(['Alpha', 'Blue'], array_column($page['items'], 'title'));
        $one = $resource->detail($this->actor, ['id' => 1, 'relation' => 'children']);
        self::assertSame(['id', 'title', 'parent_id', 'children'], array_keys($one));
        self::assertSame([['id' => 2, 'title' => 'Alpha', 'parent_id' => 1]], $one['children']['items']);
        self::assertSame($one['children'], $resource->listing($this->actor, ['query' => 'LPH', 'filter' => ['parent_id' => 1]]));
        foreach ([['sort' => 'internal'], ['filter' => ['team' => 2]], ['filter' => ['parent_id' => '1']], ['offset' => -1], ['query' => []]] as $input) {
            $this->rejected(fn () => $resource->listing($this->actor, $input));
        }
        foreach ([['id' => 3], ['id' => 1, 'relation' => 'parent'], ['id' => [1, 2]]] as $input) {
            $this->rejected(fn () => $resource->detail($this->actor, $input));
        }
        $this->rejected(fn () => $this->models->resource('user'));
        $this->actor->read = false;
        $this->rejected(fn () => $resource->detail($this->actor, ['id' => 1]));
        $this->expectException(InvalidArgumentException::class);
        AiModel::make()->fields(['id', 'internal'])->scope(fn ($q) => $q)->check(new ExampleProject);
    }

    public function test_or_in_visibility_scope_cannot_widen_filter_or_relation(): void
    {
        $this->actor->leading_or = true;
        $projects = $this->models->resource('project');
        $page = $projects->listing($this->actor, ['filter' => ['parent_id' => 1]]);
        self::assertSame([2], array_column($page['items'], 'id'));
        self::assertSame($page, $projects->detail($this->actor, ['id' => 1, 'relation' => 'children'])['children']);
        self::assertSame([], $projects->listing($this->actor, ['query' => 'unrelated'])['items']);
    }

    public function test_registered_model_cannot_change_its_published_fields(): void
    {
        $this->expectException(LogicException::class);
        $this->models->resource('project')->config->fields(['id', 'internal']);
    }

    public function test_generated_tool_uses_worker_and_requires_current_binding(): void
    {
        [$list, $get] = $this->models->definitions('project');
        self::assertSame('read', $list->effect);
        self::assertSame('integer', $list->inputSchema['properties']['filter']['properties']['parent_id']['type']);
        self::assertSame('project_get', $get->name);
        self::assertNull(app(ToolRegistry::class)->find('project_update', '1'));
        $claim = ['id' => 'one', 'name' => $list->name, 'version' => $list->version, 'reference' => 'local',
            'task_id' => 'test', 'claim_id' => 'claim', 'subject_ref' => 'bound', 'status' => 'claimed',
            'expires_at' => gmdate(DATE_ATOM, time() + 60), 'arguments' => ['filter' => ['parent_id' => 1]]];
        $http = (new Factory)->fake(function (Request $request) use ($claim) {
            $data = match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/v1/tool-calls' => [['status' => 'pending'] + $claim],
                '/api/v1/tool-calls/one/complete' => ['status' => 'completed'],
                '/api/v1/tool-calls/one/claim', '/api/v1/tool-calls/one' => $claim,
                default => self::fail('Unexpected request'),
            };

            return Factory::response(['data' => $data]);
        });
        $worker = new Worker(new Client($http, 'https://test.example', 'worker-key'), app(ToolRegistry::class));
        self::assertSame(1, $worker->runOnce());
        $http->assertSent(fn ($request) => ($request['error'] ?? null) === 'tool_forbidden');
        $this->models->resolveUsing(fn (ToolCall $call) => $call->taskId === 'test' && $call->subjectRef === 'bound' ? $this->actor : null);
        self::assertSame(1, $worker->runOnce());
        $http->assertSentCount(10);
        $body = json_decode($http->recorded()->last()[0]->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([['id' => 2, 'title' => 'Alpha', 'parent_id' => 1]], $body['result']['items']);
        $checks = 0;
        $this->models->resolveUsing(function () use (&$checks) {
            if (++$checks === 3) {
                $this->actor->read = false;
            }

            return $this->actor;
        });
        self::assertSame(1, $worker->runOnce());
        $body = json_decode($http->recorded()->last()[0]->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['claim_id' => 'claim', 'error' => 'tool_forbidden'], $body);
    }

    public function test_interactive_instructions_only_offer_approved_actions(): void
    {
        self::assertSame('', $this->models->proposalInstructions([]));
        $profile = $this->models->proposalInstructions(['project' => ['update']]);
        self::assertStringContainsString('"project":{"update":["title"]}', $profile);
        self::assertStringNotContainsString('copyDraft', $profile);
        self::assertStringNotContainsString('wrongRecord', $profile);
    }

    public function test_approval_is_specific_atomic_and_consumed_once(): void
    {
        $input = [
            ['model' => 'project', 'action' => 'update', 'id' => 1, 'values' => ['title' => ' New ']],
            ['model' => 'project', 'action' => 'create', 'values' => ['title' => 'Fresh']],
            ['model' => 'project', 'action' => 'copyDraft', 'id' => 2],
        ];
        $proposal = $this->changes->prepare($this->actor, 'task', 'org', $this->allowed, $input);
        self::assertSame(['title' => 'New'], $proposal['changes'][0]['after']);
        self::assertSame('Blue', ExampleProject::find(1)->title);
        self::assertStringNotContainsString('private', json_encode($proposal));
        $tampered = $proposal;
        $tampered['changes'][0]['input']['values']['title'] = 'Tampered';
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'org', $this->allowed, $tampered));
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'other', $this->allowed, $proposal));
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'org', [], $proposal));
        $apply = fn () => $this->changes->applyApproved($this->actor, 'task', 'org', $this->allowed, $proposal);
        $this->actor->copy = false;
        $this->rejected($apply);
        $this->actor->copy = true;
        self::assertSame(['New', 'Fresh', 'Alpha copy'], array_column(array_column($apply(), 'record'), 'title'));
        $this->rejected($apply);
        self::assertSame(5, ExampleProject::count());
    }

    public function test_action_cannot_return_an_unrelated_record(): void
    {
        $allowed = ['project' => ['wrongRecord']];
        $proposal = $this->changes->prepare($this->actor, 'task', 'org', $allowed, [
            ['model' => 'project', 'action' => 'wrongRecord', 'id' => 1],
        ]);
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'org', $allowed, $proposal));
    }

    public function test_an_unapproved_visible_change_from_a_save_observer_rolls_back(): void
    {
        $proposal = $this->changes->prepare($this->actor, 'task', 'org', $this->allowed, [
            ['model' => 'project', 'action' => 'update', 'id' => 2, 'values' => ['title' => 'Edited']],
        ]);
        ExampleProject::updating(function ($project) {
            $project->parent_id = null;
        });
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'org', $this->allowed, $proposal));
        self::assertSame('Alpha', ExampleProject::find(2)->title);
        self::assertSame(1, ExampleProject::find(2)->parent_id);
    }

    public function test_invalid_writes_and_stale_or_expired_proposals_are_rejected(): void
    {
        $input = ['model' => 'project', 'action' => 'update', 'id' => 1, 'values' => ['title' => 'New']];
        foreach ([['action' => 'delete'], ['values' => ['team' => 5]], ['values' => ['title' => 'x']], ['id' => 3]] as $override) {
            $this->rejected(fn () => $this->changes->prepare($this->actor, 'task', 'org', $this->allowed, [$override + $input]));
        }
        $proposal = $this->changes->prepare($this->actor, 'task', 'org', $this->allowed, [$input]);
        ExampleProject::find(1)->update(['title' => 'Changed']);
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'org', $this->allowed, $proposal));
        $proposal = $this->changes->prepare($this->actor, 'task', 'org', $this->allowed, [$input]);
        DB::table('hofmatic_ai_proposals')->update(['expires_at' => now()->subMinute()]);
        $this->rejected(fn () => $this->changes->applyApproved($this->actor, 'task', 'org', $this->allowed, $proposal));
        self::assertSame('Changed', ExampleProject::find(1)->title);
    }
}
