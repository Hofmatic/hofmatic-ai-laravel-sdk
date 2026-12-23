<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;

final class ToolRegistry
{
    /** @var array<string, array<string, LocalTool>> */
    private array $tools = [];

    private array $visibility = [];

    public function register(LocalTool $tool, ?Closure $visible = null): void
    {
        $definition = $tool->definition();
        if (isset($this->tools[$definition->name][$definition->version])) {
            throw new LogicException('A local HofmaticAI tool with this name and version is already registered.');
        }

        $this->tools[$definition->name][$definition->version] = $tool;
        $this->visibility[$definition->name][$definition->version] = $visible;
    }

    /** One current release per name. Older versions stay addressable for outstanding claims. */
    public function definitions(Authenticatable $actor, string $channel = 'chat'): array
    {
        $result = [];
        foreach (array_keys($this->tools) as $name) {
            if ($definition = $this->visible($actor, $name, $channel)) {
                $result[$name] = $definition;
            }
        }

        return $result;
    }

    public function visible(Authenticatable $actor, string $name, string $channel = 'chat'): ?ToolDefinition
    {
        $version = array_key_last($this->tools[$name] ?? []);
        if ($version === null) {
            return null;
        }
        $visible = $this->visibility[$name][$version];

        return $visible === null || $visible($actor, $channel) ? $this->tools[$name][$version]->definition() : null;
    }

    public function find(string $name, string $version): ?LocalTool
    {
        return $this->tools[$name][$version] ?? null;
    }
}
