<?php

declare(strict_types=1);

namespace Hofmatic\AI\Events;

use DateTimeImmutable;
use Hofmatic\AI\Data\Fields;

final readonly class Event
{
    public function __construct(
        public int $id,
        public string $type,
        public ?string $taskId,
        public array $data,
        public DateTimeImmutable $createdAt,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            Fields::integer($data, 'id'),
            Fields::text($data, 'type'),
            Fields::optionalText($data, 'task_id'),
            Fields::array($data, 'data'),
            Fields::date($data, 'created_at'),
        );
    }
}
