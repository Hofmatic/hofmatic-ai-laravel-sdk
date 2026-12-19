<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use LogicException;

final class ToolRegistry
{
    /** @var array<string, array<string, LocalTool>> */
    private array $tools = [];

    public function register(LocalTool $tool): void
    {
        $definition = $tool->definition();
        if (isset($this->tools[$definition->name][$definition->version])) {
            throw new LogicException('A local HofmaticAI tool with this name and version is already registered.');
        }

        $this->tools[$definition->name][$definition->version] = $tool;
    }

    public function find(string $name, string $version): ?LocalTool
    {
        return $this->tools[$name][$version] ?? null;
    }
}
