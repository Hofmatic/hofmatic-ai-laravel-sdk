<?php

declare(strict_types=1);

namespace Hofmatic\AI;

use Hofmatic\AI\Chat\ApiChat;
use Hofmatic\AI\Chat\AttachmentTool;
use Hofmatic\AI\Chat\ChatController;
use Hofmatic\AI\Chat\ChatDriver;
use Illuminate\Support\Facades\Route;
use Hofmatic\AI\Console\CheckConnection;
use Hofmatic\AI\Console\Discover;
use Hofmatic\AI\Console\Work;
use Hofmatic\AI\Events\EventFeed;
use Hofmatic\AI\Models\ModelRegistry;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

final class HofmaticAIServiceProvider extends ServiceProvider
{
    public const WORKER_CLIENT = 'hofmatic-ai.worker-client';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hofmatic-ai.php', 'hofmatic-ai');
        $this->app->bindIf(ChatDriver::class, ApiChat::class);

        $this->app->singleton(Client::class, fn (Application $app) => $this->makeClient($app, 'key'));
        $this->app->singleton(self::WORKER_CLIENT, fn (Application $app) => $this->makeClient($app, 'worker_key'));
        $this->app->singleton(EventFeed::class, fn (Application $app) => new EventFeed(
            $app->make(Client::class),
            $app->make(Dispatcher::class),
        ));
        $this->app->singleton(ToolRegistry::class, function () {
            $registry = new ToolRegistry;
            $registry->register(new AttachmentTool, static fn ($actor, $channel) => $channel === 'chat'
                && \Hofmatic\AI\Chat\ChatPermissions::forUser($actor)->allows('upload'));

            return $registry;
        });
        $this->app->singleton(ModelRegistry::class);
        $this->app->singleton(Worker::class, function (Application $app) {
            $app->make(ModelRegistry::class);
            return new Worker($app->make(self::WORKER_CLIENT), $app->make(ToolRegistry::class));
        });
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'hofmatic-ai');
        if ($this->app['config']->get('hofmatic-ai.chat_enabled')) {
            if (! $this->app->routesAreCached()) {
                $guard = config('hofmatic-ai.chat_guard');
                Route::prefix(config('hofmatic-ai.chat_path'))->name('hofmatic-ai.chat.')
                    ->middleware(['web', $guard ? 'auth:'.$guard : 'auth', ...config('hofmatic-ai.chat_middleware', [])])
                    ->group(function () {
                        Route::get('/', [ChatController::class, 'page'])->name('index');
                        Route::post('/command', [ChatController::class, 'command'])->name('command');
                        Route::get('/assets/{file}', [ChatController::class, 'asset'])->name('asset');
                    });
            }
        }
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/hofmatic-ai.php' => config_path('hofmatic-ai.php')], 'hofmatic-ai-config');
            $this->publishesMigrations([
                __DIR__.'/../database/migrations/create_hofmatic_ai_proposals_table.php.stub'
                    => database_path('migrations/2026_01_01_000000_create_hofmatic_ai_proposals_table.php'),
            ], 'hofmatic-ai-models');
            $this->commands([CheckConnection::class, Work::class, Discover::class]);
        }
    }

    private function makeClient(Application $app, string $keySetting): Client
    {
        $config = $app['config']->get('hofmatic-ai');

        return new Client(
            $app->make(Factory::class),
            (string) $config['url'],
            (string) $config[$keySetting],
            (bool) $config['allow_insecure_http'],
            (int) $config['connect_timeout'],
            (int) $config['timeout'],
            (int) $config['attempts'],
            (int) $config['maximum_retry_delay_ms'],
        );
    }
}
