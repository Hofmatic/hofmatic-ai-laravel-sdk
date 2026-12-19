<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use InvalidArgumentException;

final readonly class ToolDefinition
{
    public function __construct(
        public string $name,
        public string $description,
        public string $version,
        public array $inputSchema,
        public string $effect,
        public array $outputSchema = [],
    ) {
        if (trim($name) === '' || trim($description) === '' || trim($version) === '' || trim($effect) === '') {
            throw new InvalidArgumentException('Local tools require a name, description, version and effect.');
        }
    }

    public function toArray(): array
    {
        $definition = [
            'name' => $this->name,
            'description' => $this->description,
            'version' => $this->version,
            'input_schema' => (object) $this->inputSchema,
            'effect' => $this->effect,
        ];

        if ($this->outputSchema !== []) {
            $definition['output_schema'] = (object) $this->outputSchema;
        }

        return $definition;
    }
}
