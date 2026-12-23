<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use DateTimeImmutable;

final readonly class ApprovalRequest
{
    public function __construct(
        public string $id,
        public string $taskId,
        public string $kind,
        public string $operation,
        public string $status,
        public int $version,
        public string $binding,
        public array $choices,
        public DateTimeImmutable $expiresAt,
        public ?string $decision,
        public ?string $receipt,
        public ?string $sourceRef,
        public ?string $sourceVersion,
        public ?string $sourceLabel,
        public ?string $moduleRef,
        public ?TaskSnapshot $ready = null,
    ) {}

    public static function fromArray(array $data, ?TaskSnapshot $ready = null): self
    {
        return new self(
            Fields::text($data, 'id'),
            Fields::text($data, 'task_id'),
            Fields::text($data, 'kind'),
            Fields::text($data, 'operation'),
            Fields::text($data, 'status'),
            Fields::integer($data, 'version'),
            Fields::text($data, 'binding'),
            Fields::array($data, 'choices'),
            Fields::date($data, 'expires_at'),
            Fields::optionalText($data, 'decision'),
            Fields::optionalText($data, 'receipt'),
            Fields::optionalText($data, 'source_ref'),
            Fields::optionalText($data, 'source_version'),
            Fields::optionalText($data, 'source_label'),
            Fields::optionalText($data, 'module_ref'),
            $ready,
        );
    }
}
