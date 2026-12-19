<?php

declare(strict_types=1);

use Hofmatic\AI\Client;
use Hofmatic\AI\Events\Event;
use Hofmatic\AI\Events\EventFeed;
use Hofmatic\AI\Exceptions\ProtocolException;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;

final class EventFeedTest extends TestCase
{
    public function test_recovery_refreshes_state_and_commits_cursor_after_delivery(): void
    {
        $events = [$this->row(7), $this->row(11)];
        $steps = [];
        $http = (new Factory)->fake(fn () => Factory::response(['data' => $events]));
        $dispatcher = new Dispatcher;
        $dispatcher->listen(Event::class, function (Event $event) use (&$steps) {
            $steps[] = 'event-'.$event->id;
        });
        $feed = new EventFeed(new Client($http, 'https://test.example', 'test-key'), $dispatcher);

        $after = $feed->recover(4, function () use (&$steps) {
            $steps[] = 'refresh';
        }, function (int $id) use (&$steps) {
            $steps[] = 'checkpoint-'.$id;
        }, 'task-1', 10);

        self::assertSame(11, $after);
        self::assertSame(['refresh', 'event-7', 'checkpoint-7', 'event-11', 'checkpoint-11'], $steps);
        $http->assertSent(fn (Request $request) => $request->url() === 'https://test.example/api/v1/task-events?after=4&limit=10&task_id=task-1');
    }

    public function test_out_of_order_page_does_not_dispatch_or_commit_partial_events(): void
    {
        $events = [$this->row(11), $this->row(7)];
        $http = (new Factory)->fake(fn () => Factory::response(['data' => $events]));
        $dispatcher = new Dispatcher;
        $dispatcher->listen(Event::class, fn () => self::fail('Invalid pages must be discarded.'));
        $feed = new EventFeed(new Client($http, 'https://test.example', 'test-key'), $dispatcher);

        $this->expectException(ProtocolException::class);
        $feed->dispatch(4, fn () => self::fail('Checkpoint must not advance.'), 'task-1');
    }

    private function row(int $id): array
    {
        return [
            'id' => $id,
            'type' => 'task.updated',
            'task_id' => 'task-1',
            'data' => ['status' => 'running'],
            'created_at' => '2026-12-19T10:00:00Z',
        ];
    }
}
