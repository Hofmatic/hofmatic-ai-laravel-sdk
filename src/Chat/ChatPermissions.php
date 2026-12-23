<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;

final class ChatPermissions
{
    private array $abilities = [];
    private string $workspace = 'default';

    public static function make(): self
    {
        return new self;
    }

    public static function forUser(Authenticatable $user): self
    {
        if (method_exists($user, 'hofmaticChat')) {
            return $user->hofmaticChat();
        }
        $gate = app(Gate::class)->forUser($user);

        return self::make()->chat($gate->allows('hofmatic-ai.chat'))
            ->viewBalance($gate->allows('hofmatic-ai.balance'))
            ->allow('upload', $gate->allows('hofmatic-ai.upload'))
            ->allow('decide', $gate->allows('hofmatic-ai.decide'));
    }

    public function scope(string|int $workspace): self
    {
        if (trim((string) $workspace) === '') {
            throw new \InvalidArgumentException('A chat workspace must have an identifier.');
        }
        $this->workspace = (string) $workspace;

        return $this;
    }

    public function workspace(): string
    {
        return $this->workspace;
    }

    public function chat(bool $allowed): self
    {
        return $this->allow('chat', $allowed);
    }

    public function viewBalance(bool $allowed): self
    {
        return $this->allow('balance', $allowed);
    }

    public function allow(string $ability, bool $allowed): self
    {
        $this->abilities[$ability] = $allowed;

        return $this;
    }

    public function allows(string $ability): bool
    {
        return $this->abilities[$ability] ?? false;
    }
}
