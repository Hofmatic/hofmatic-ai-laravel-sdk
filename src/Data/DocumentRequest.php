<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use InvalidArgumentException;

final readonly class DocumentRequest
{
    public function __construct(
        public string $name,
        public int $bytes,
        public string $sha256,
        public string $mediaType,
        public string $sourceRef,
        public string $sourceVersion,
        public string $conversationId,
        public ?string $parentId = null,
        public ?string $role = null,
    ) {
        if ($bytes < 1 || ! preg_match('/\A[0-9a-f]{64}\z/', $sha256)) {
            throw new InvalidArgumentException('HofmaticAI documents require an exact length and SHA-256 digest.');
        }
    }

    public function toArray(): array
    {
        return array_filter([
            'name' => $this->name,
            'bytes' => $this->bytes,
            'sha256' => $this->sha256,
            'media_type' => $this->mediaType,
            'source_ref' => $this->sourceRef,
            'source_version' => $this->sourceVersion,
            'conversation_id' => $this->conversationId,
            'parent_id' => $this->parentId,
            'role' => $this->role,
        ], fn ($value) => $value !== null);
    }
}
