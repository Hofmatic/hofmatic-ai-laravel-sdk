<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class AiAction
{
    public function __construct(public string $description, public bool $approval = true, public bool $createsRecord = false)
    {
        if (! $approval || trim($description) === '') {
            throw new InvalidArgumentException('Model actions require a description and personal approval.');
        }
    }
}
