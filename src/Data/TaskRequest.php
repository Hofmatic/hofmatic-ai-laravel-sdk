<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use InvalidArgumentException;
use SensitiveParameter;

final readonly class TaskRequest
{
    /**
     * @param  list<DocumentReference>  $documentIds
     * @param  list<string>  $tools
     */
    public function __construct(
        public string $reference,
        #[SensitiveParameter] public string $instruction,
        public string $subjectRef,
        public ?string $conversationId = null,
        public ?string $agentId = null,
        public ?string $toolsetId = null,
        public array $documentIds = [],
        public array $tools = [],
        #[SensitiveParameter] public array $context = [],
        public array $outputSchema = [],
        public ?int $maxSteps = null,
    ) {
        if (trim($reference) === '' || trim($instruction) === '' || trim($subjectRef) === ''
            || ($maxSteps !== null && $maxSteps < 1)) {
            throw new InvalidArgumentException('HofmaticAI tasks require a reference, instruction, subject and valid step limit.');
        }
        if (($context['interactive'] ?? false) === true && $maxSteps !== null && ($maxSteps < 2 || $maxSteps > 32)) {
            throw new InvalidArgumentException('Interactive HofmaticAI tasks accept between 2 and 32 steps.');
        }

        if (! array_is_list($documentIds) || array_filter($documentIds, fn ($document) => ! $document instanceof DocumentReference) !== []) {
            throw new InvalidArgumentException('Task sources must be a list of versioned document references.');
        }

        if (! array_is_list($tools) || array_filter($tools, fn ($tool) => ! is_string($tool) || $tool === '') !== []) {
            throw new InvalidArgumentException('Tool references must be a list of non-empty strings.');
        }
    }

    public function toArray(): array
    {
        return array_filter([
            'reference' => $this->reference,
            'instruction' => $this->instruction,
            'subject_ref' => $this->subjectRef,
            'conversation_id' => $this->conversationId,
            'agent_id' => $this->agentId,
            'toolset_id' => $this->toolsetId,
            'document_ids' => array_map(fn (DocumentReference $document) => $document->toArray(), $this->documentIds) ?: null,
            'tools' => $this->tools ?: null,
            'context' => $this->context ?: null,
            'output_schema' => $this->outputSchema ?: null,
            'max_steps' => $this->maxSteps,
        ], fn ($value) => $value !== null);
    }
}
