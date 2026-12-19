<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

final readonly class TaskResult
{
    public function __construct(
        public string $id,
        public string $taskId,
        public array $output,
        public array $openPoints,
        public array $evidence = [],
        public array $artifacts = [],
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            Fields::text($data, 'id'),
            Fields::text($data, 'task_id'),
            Fields::array($data, 'output'),
            Fields::array($data, 'open_points'),
            array_key_exists('evidence', $data) ? Fields::array($data, 'evidence') : [],
            array_key_exists('artifacts', $data) ? Fields::array($data, 'artifacts') : [],
        );
    }
}
