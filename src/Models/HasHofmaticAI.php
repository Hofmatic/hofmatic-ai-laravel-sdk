<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

trait HasHofmaticAI
{
    abstract public function hofmaticAI(): AiModel;

    public static function registerHofmaticAI(string $name): void
    {
        app(ModelRegistry::class)->register($name, static::class);
    }
}
