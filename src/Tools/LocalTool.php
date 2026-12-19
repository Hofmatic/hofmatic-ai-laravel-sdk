<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

interface LocalTool
{
    public function definition(): ToolDefinition;

    /** Verify the current local task binding, actor, record rights and permitted input. */
    public function authorize(ToolCall $call): bool;

    /**
     * Recheck rights at the domain boundary. Store a mutation and its receipt
     * atomically under the stable call ID before returning an object result.
     * Throw ToolRejected for a known refusal. Other failures leave the claim for recovery.
     */
    public function execute(ToolCall $call): array;
}
