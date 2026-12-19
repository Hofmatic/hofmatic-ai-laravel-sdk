<?php

declare(strict_types=1);

namespace Hofmatic\AI\Examples;

use Closure;
use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Hofmatic\AI\Tools\ToolRejected;

final class FixtureLookup implements LocalTool
{
    /** @param Closure(string, string, string, string): bool $canReadFixture */
    public function __construct(private readonly Closure $canReadFixture) {}

    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            name: 'fixture_lookup',
            description: 'Read the title of the approved sample fixture.',
            version: '1',
            inputSchema: ['type' => 'object', 'additionalProperties' => false],
            effect: 'read',
            outputSchema: [
                'type' => 'object',
                'properties' => ['title' => ['type' => 'string']],
                'required' => ['title'],
                'additionalProperties' => false,
            ],
        );
    }

    public function authorize(ToolCall $call): bool
    {
        return $call->arguments === [] && ($this->canReadFixture)(
            $call->taskId,
            $call->reference,
            $call->subjectRef,
            $call->name,
        );
    }

    public function execute(ToolCall $call): array
    {
        if (! $this->authorize($call)) {
            throw new ToolRejected;
        }

        return ['title' => 'Illustrative requirements'];
    }
}
