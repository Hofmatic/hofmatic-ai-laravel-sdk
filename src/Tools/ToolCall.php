<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use DateTimeImmutable;
use Hofmatic\AI\Data\Fields;
use Hofmatic\AI\Exceptions\ProtocolException;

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
        public bool $publicRead = false,
    ) {}

    public static function fromArray(array $data): self
    {
        $version = $data['version'] ?? null;
        if (is_int($version)) {
            $data['version'] = (string) $version;
        }
        if (array_key_exists('public_read', $data) && ! is_bool($data['public_read'])) {
            throw new ProtocolException('HofmaticAI returned an invalid public_read field.');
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
            $data['public_read'] ?? false,
        );
    }
}
