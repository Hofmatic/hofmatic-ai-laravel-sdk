<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Events\EventFeed;
use Hofmatic\AI\HofmaticAIServiceProvider;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;

final class ProviderTest extends TestCase
{
    public function test_provider_uses_laravel_http_factory_and_distinct_worker_credentials(): void
    {
        $app = new Application(dirname(__DIR__));
        $app->instance('config', new Repository(['hofmatic-ai' => [
            'url' => 'https://test.example',
            'key' => 'request-key',
            'worker_key' => 'worker-key',
        ]]));
        $http = (new Factory)->fake(fn () => Factory::response(['data' => []]));
        $app->instance(Factory::class, $http);

        (new HofmaticAIServiceProvider($app))->register();
        $app->make(Client::class)->get('context');
        self::assertSame(0, $app->make(Worker::class)->runOnce());
        self::assertInstanceOf(EventFeed::class, $app->make(EventFeed::class));
        $http->assertSent(fn (Request $request) => str_ends_with($request->url(), '/context')
            && $request->header('Authorization') === ['Bearer request-key']);
        $http->assertSent(fn (Request $request) => str_contains($request->url(), '/tool-calls?')
            && $request->header('Authorization') === ['Bearer worker-key']);
    }

    public function test_worker_does_not_fall_back_to_the_task_key(): void
    {
        $app = new Application(dirname(__DIR__));
        $app->instance('config', new Repository(['hofmatic-ai' => [
            'url' => 'https://test.example',
            'key' => 'request-key',
            'worker_key' => null,
        ]]));
        $http = (new Factory)->fake();
        $app->instance(Factory::class, $http);
        (new HofmaticAIServiceProvider($app))->register();

        try {
            $app->make(Worker::class)->runOnce();
            self::fail('Expected an invalid key.');
        } catch (InvalidArgumentException) {
            $http->assertNothingSent();
        }
    }
}
