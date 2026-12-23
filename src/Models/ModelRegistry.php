<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

use Closure;
use Hofmatic\AI\Chat\ChatBinding;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\Tools\ToolRejected;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class ModelRegistry
{
    /** @var array<string, ModelResource> */
    private array $resources = [];
    private array $definitions = [];
    private ?Closure $resolve = null;

    public function __construct(private readonly ToolRegistry $tools) {}

    /** @param class-string<Model> $class */
    public function register(string $name, string $class): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,59}$/D', $name) || isset($this->resources[$name])
            || ! is_subclass_of($class, Model::class) || ! in_array(HasHofmaticAI::class, class_uses_recursive($class), true)
            || in_array($class, array_column($this->resources, 'class'), true)) {
            throw new InvalidArgumentException('Use a unique name and an explicit HasHofmaticAI model.');
        }
        $model = new $class;
        $config = clone $model->hofmaticAI();
        $config->check($model);
        $resource = new ModelResource($name, $class, $config, $this);
        $this->resources[$name] = $resource;
        foreach (['list', 'get'] as $operation) {
            $tool = new ModelTool($this, $resource, $operation);
            $this->tools->register($tool, static function (Authenticatable $actor) use ($resource) {
                try {
                    $resource->permit($actor, 'viewAny');
                    return true;
                } catch (ToolRejected) {
                    return false;
                }
            });
            $this->definitions[$name][] = $tool->definition();
        }
    }

    /** Resolve a current local actor only after checking the task, subject, grant and arguments. */
    public function resolveUsing(Closure $resolve): void
    {
        $this->resolve = $resolve;
    }

    public function actor(ToolCall $call): ?Authenticatable
    {
        if ($call->expiresAt <= now()) {
            return null;
        }
        if (ChatBinding::owns($call)) {
            return ChatBinding::actor($call);
        }

        return $this->resolve ? ($this->resolve)($call) : null;
    }

    public function operations(Authenticatable $actor): array
    {
        $allowed = [];
        foreach ($this->resources as $name => $resource) {
            $config = $resource->config;
            try {
                $resource->permit($actor, 'viewAny');
                $allowed[$name] = array_keys($config->actions);
                if ($config->updateRules) {
                    $allowed[$name][] = 'update';
                }
            } catch (ToolRejected) {
                // A create-only policy may still allow a new record.
            }
            if ($config->createRules) {
                try {
                    $resource->permit($actor, 'create');
                    $allowed[$name][] = 'create';
                } catch (ToolRejected) {
                    continue;
                }
            }
        }

        return array_filter($allowed);
    }

    public function resource(string $name): ModelResource
    {
        return $this->resources[$name] ?? throw new ToolRejected;
    }

    public function forClass(string $class): ModelResource
    {
        foreach ($this->resources as $resource) {
            if ($resource->class === $class) {
                return $resource;
            }
        }

        throw new ToolRejected;
    }

    public function definitions(string ...$names): array
    {
        $definitions = [];
        foreach ($names as $name) {
            array_push($definitions, ...($this->definitions[$name] ?? throw new ToolRejected));
        }

        return $definitions;
    }

    /** Offer the interactive agent only operations selected for this task. */
    public function proposalInstructions(array $permissions): string
    {
        $allowed = [];
        foreach ($permissions as $name => $operations) {
            $config = $this->resource($name)->config;
            if ($config->createRules && in_array('create', $operations, true)) {
                $allowed[$name]['create'] = array_keys($config->createRules);
            }
            if ($config->updateRules && in_array('update', $operations, true)) {
                $allowed[$name]['update'] = array_keys($config->updateRules);
            }
            $actions = array_intersect_key($config->actions, array_flip($operations));
            if ($actions) {
                $allowed[$name]['actions'] = $actions;
            }
        }

        return $allowed ? 'Use propose with proposal.changes (1-50 entries). Each entry has model and action. '
            .'Include id except for create. Only create and update take values (object). '
            .'Never claim a proposal was applied. Allowed models, actions and fields: '.json_encode($allowed, JSON_THROW_ON_ERROR) : '';
    }
}
