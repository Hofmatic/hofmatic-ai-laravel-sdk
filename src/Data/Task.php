<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use DateTimeImmutable;

final readonly class Task
{
    public function __construct(
        public string $id,
        public string $reference,
        public string $subjectRef,
        public string $status,
        public ?string $conversationId,
        public ?string $resultId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public array $actions = [],
        public ?int $step = null,
        public ?DateTimeImmutable $expiresAt = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            Fields::text($data, 'id'),
            Fields::text($data, 'reference'),
            Fields::text($data, 'subject_ref'),
            Fields::text($data, 'status'),
            Fields::optionalText($data, 'conversation_id'),
            Fields::optionalText($data, 'result_id'),
            Fields::date($data, 'created_at'),
            Fields::date($data, 'updated_at'),
            isset($data['actions']) ? Fields::array($data, 'actions') : [],
            isset($data['step']) ? Fields::integer($data, 'step') : null,
            isset($data['expires_at']) ? Fields::date($data, 'expires_at') : null,
        );
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['completed', 'failed', 'cancelled'], true);
    }
}
