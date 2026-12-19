<?php

declare(strict_types=1);

namespace Hofmatic\AI;

use Hofmatic\AI\Console\CheckConnection;
use Hofmatic\AI\Console\Work;
use Hofmatic\AI\Events\EventFeed;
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

        $this->app->singleton(Client::class, fn (Application $app) => $this->makeClient($app, 'key'));
        $this->app->singleton(self::WORKER_CLIENT, fn (Application $app) => $this->makeClient($app, 'worker_key'));
        $this->app->singleton(EventFeed::class, fn (Application $app) => new EventFeed(
            $app->make(Client::class),
            $app->make(Dispatcher::class),
        ));
        $this->app->singleton(ToolRegistry::class);
        $this->app->singleton(Worker::class, fn (Application $app) => new Worker(
            $app->make(self::WORKER_CLIENT),
            $app->make(ToolRegistry::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/hofmatic-ai.php' => config_path('hofmatic-ai.php')], 'hofmatic-ai-config');
            $this->commands([CheckConnection::class, Work::class]);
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
