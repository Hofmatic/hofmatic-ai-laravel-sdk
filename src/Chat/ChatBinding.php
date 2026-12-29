<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Hofmatic\AI\Registration\RegistrationManager;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/** Resolve the same local actor from a released API claim, including in an independent worker. */
final class ChatBinding
{
    public static function owns(ToolCall $call): bool
    {
        return str_starts_with($call->reference, 'sdk-turn-') && str_starts_with($call->subjectRef, 'sdk-chat-');
    }

    private static function key(string $id): string
    {
        $registration = app(RegistrationManager::class);
        $scope = $registration->managed()
            ? json_encode([rtrim((string) config('hofmatic-ai.url'), '/'), $registration->identity()], JSON_THROW_ON_ERROR)
            : config('hofmatic-ai.connection_id');

        return 'hofmatic:binding:'.hash('sha256', $scope.'|'.$id);
    }

    public static function bind(Authenticatable $actor, ChatPermissions $access, array $thread): void
    {
        $binding = [
            'user' => $actor->getAuthIdentifier(), 'class' => $actor::class, 'workspace' => $access->workspace(),
            'reference' => $thread['reference'], 'subject' => $thread['subject'], 'conversation' => $thread['conversation'],
            'tools' => $thread['tools'], 'files' => $thread['files'],
        ];
        Cache::put(self::key($thread['task']), Crypt::encrypt($binding), now()->addDay());
    }

    private static function read(ToolCall $call): ?array
    {
        $stored = Cache::get(self::key($call->taskId));
        if (! $stored || ! self::owns($call) || $call->expiresAt <= now()) {
            return null;
        }
        $data = Crypt::decrypt($stored);

        return $data['reference'] === $call->reference && $data['subject'] === $call->subjectRef
            && $data['conversation'] === $call->conversationId && ($data['tools'][$call->name] ?? null) === $call->version
            ? $data : null;
    }

    public static function actor(ToolCall $call): ?Authenticatable
    {
        $data = self::read($call);
        if (! $data) {
            return null;
        }
        $guard = auth(config('hofmatic-ai.chat_guard'));
        $actor = $guard->user();
        if (! $actor && method_exists($guard, 'getProvider')) {
            $actor = $guard->getProvider()->retrieveById($data['user']);
        }
        if (! $actor || $actor::class !== $data['class'] || $actor->getAuthIdentifier() !== $data['user']) {
            return null;
        }
        $access = ChatPermissions::forUser($actor);
        if (! $access->allows('chat') || ! $access->allows('decide') || $access->workspace() !== $data['workspace']) {
            return null;
        }
        $definition = app(ToolRegistry::class)->visible($actor, $call->name);

        return $definition?->version === $call->version ? $actor : null;
    }

    public static function file(ToolCall $call, string $id): ?array
    {
        return self::read($call)['files'][$id] ?? null;
    }
}
