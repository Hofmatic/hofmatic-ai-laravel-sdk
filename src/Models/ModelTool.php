<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Hofmatic\AI\Tools\ToolRejected;
use Hofmatic\AI\Tools\VerifiesReadResult;

final readonly class ModelTool implements LocalTool, VerifiesReadResult
{
    private ToolDefinition $tool;

    public function __construct(private ModelRegistry $registry, private ModelResource $resource, private string $operation)
    {
        $list = $operation === 'list';
        $config = $resource->config;
        $model = new ($resource->class);
        $properties = [];
        if ($list) {
            $properties['offset'] = ['type' => 'integer'];
            if ($config->searchable) {
                $properties['query'] = ['type' => 'string', 'maxLength' => 100];
            }
            if ($config->sortable) {
                $properties['sort'] = ['type' => 'string', 'enum' => $config->sortable];
                $properties['direction'] = ['type' => 'string', 'enum' => ['asc', 'desc']];
            }
            if ($config->filterable) {
                $columns = [];
                foreach ($config->filterable as $column) {
                    $type = $resource->filterType($column);
                    $columns[$column] = $type === 'string' ? ['type' => 'string', 'maxLength' => 256] : ['type' => $type];
                }
                $properties['filter'] = ['type' => 'object', 'properties' => $columns, 'additionalProperties' => false];
            }
        } else {
            $properties['id'] = ['type' => $model->getKeyType() === 'int' ? 'integer' : 'string'];
            if ($config->relations) {
                $properties['relation'] = ['type' => 'string', 'enum' => $config->relations];
                $properties['offset'] = ['type' => 'integer'];
            }
        }
        $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
        if (! $list) {
            $schema['required'] = ['id'];
        }
        $description = ($list ? 'List up to 25 records. Continue with next_offset. ' : 'Read one record by id. ')
            .$config->description.' Fields: '.implode(', ', $config->fields);
        $version = substr(hash('sha256', json_encode([$resource->class, $description, $schema], JSON_THROW_ON_ERROR)), 0, 20);
        $this->tool = new ToolDefinition($resource->name.'_'.$operation, $description, $version, $schema, 'read');
    }

    public function definition(): ToolDefinition
    {
        return $this->tool;
    }

    public function authorize(ToolCall $call): bool
    {
        return $call->name === $this->tool->name && $call->version === $this->tool->version
            && $this->registry->actor($call) !== null;
    }

    public function execute(ToolCall $call): array
    {
        if ($call->name !== $this->tool->name || $call->version !== $this->tool->version
            || ! ($actor = $this->registry->actor($call))) {
            throw new ToolRejected;
        }
        $result = $this->operation === 'list'
            ? $this->resource->listing($actor, $call->arguments)
            : $this->resource->detail($actor, $call->arguments);
        if (strlen(json_encode($result, JSON_THROW_ON_ERROR)) > 150000) {
            throw new ToolRejected;
        }

        return $result;
    }

    public function stillVisible(ToolCall $call, array $result): bool
    {
        try {
            return $this->execute($call) === $result;
        } catch (ToolRejected) {
            return false;
        }
    }
}
