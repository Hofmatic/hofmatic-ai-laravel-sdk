<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use DateTimeImmutable;

final readonly class Balance
{
    public function __construct(
        public float $weekRemainingPercent,
        public float $extraTokens,
        public ?DateTimeImmutable $renewsAt,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            Fields::number($data, 'week_remaining_percent'),
            Fields::number($data, 'extra_tokens'),
            isset($data['renews_at']) ? Fields::date($data, 'renews_at') : null,
        );
    }
}
