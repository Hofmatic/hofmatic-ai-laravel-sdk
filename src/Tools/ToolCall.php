<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use DateTimeImmutable;
use Hofmatic\AI\Data\Fields;

final readonly class ToolCall
{
    public function __construct(
        public string $id,
        public string $taskId,
        public string $reference,
        public string $subjectRef,
        public string $name,
        public string $version,
        public string $claimId,
        public array $arguments,
        public DateTimeImmutable $expiresAt,
        public ?string $conversationId = null,
    ) {}

    public static function fromArray(array $data): self
    {
        $version = $data['version'] ?? null;
        if (is_int($version)) {
            $data['version'] = (string) $version;
        }

        return new self(
            Fields::text($data, 'id'),
            Fields::text($data, 'task_id'),
            Fields::text($data, 'reference'),
            Fields::text($data, 'subject_ref'),
            Fields::text($data, 'name'),
            Fields::text($data, 'version'),
            Fields::text($data, 'claim_id'),
            Fields::array($data, 'arguments'),
            Fields::date($data, 'expires_at'),
            Fields::optionalText($data, 'conversation_id'),
        );
    }
}
