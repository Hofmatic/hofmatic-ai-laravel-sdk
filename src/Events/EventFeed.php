<?php

declare(strict_types=1);

namespace Hofmatic\AI\Events;

use Hofmatic\AI\Client;
use Hofmatic\AI\Exceptions\ProtocolException;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;

final class EventFeed
{
    public function __construct(private readonly Client $client, private readonly ?Dispatcher $dispatcher = null) {}

    /** @return list<Event> */
    public function poll(int $after = 0, ?string $taskId = null, int $limit = 50): array
    {
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Use a non-negative event cursor and a limit between 1 and 100.');
        }

        $query = ['after' => $after, 'limit' => $limit];
        if ($taskId !== null) {
            $query['task_id'] = $taskId;
        }

        $data = $this->client->get($taskId === null ? 'events' : 'task-events', $query);
        if (! array_is_list($data) || count($data) > $limit) {
            throw new ProtocolException('HofmaticAI returned an invalid event page.');
        }

        $events = [];
        $previousId = $after;
        foreach ($data as $row) {
            if (! is_array($row)) {
                throw new ProtocolException('HofmaticAI returned an invalid event.');
            }

            $event = Event::fromArray($row);
            if ($event->id <= $previousId || ($taskId !== null && $event->taskId !== $taskId)) {
                throw new ProtocolException('HofmaticAI returned events outside the requested cursor scope or order.');
            }

            $events[] = $event;
            $previousId = $event->id;
        }

        return $events;
    }

    /**
     * The caller persists each applied cursor. Consumers must tolerate replay if
     * a process stops after handling an event and before persisting its cursor.
     *
     * @param  callable(int):void  $checkpoint
     */
    public function dispatch(int $after, callable $checkpoint, ?string $taskId = null, int $limit = 50): int
    {
        if ($this->dispatcher === null) {
            throw new InvalidArgumentException('An event dispatcher is needed to dispatch HofmaticAI events.');
        }

        foreach ($this->poll($after, $taskId, $limit) as $event) {
            $this->dispatcher->dispatch($event);
            $checkpoint($event->id);
            $after = $event->id;
        }

        return $after;
    }

    /**
     * Re-read authorized task, approval and balance state after interruption and
     * resume from the last applied cursor. Use zero only for deliberate replay.
     *
     * @param  callable():void  $refreshState
     * @param  callable(int):void  $checkpoint
     */
    public function recover(int $after, callable $refreshState, callable $checkpoint, ?string $taskId = null, int $limit = 50): int
    {
        $refreshState();

        return $this->dispatch($after, $checkpoint, $taskId, $limit);
    }
}
