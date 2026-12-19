<?php

declare(strict_types=1);

namespace Hofmatic\AI\Facades;

use Hofmatic\AI\Client;
use Illuminate\Support\Facades\Facade;

/** @mixin Client */
final class HofmaticAI extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
