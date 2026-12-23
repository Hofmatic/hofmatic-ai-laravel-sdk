<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

/** Explicit model capabilities. Never infer permissions from fillable or the database. */
final class AiModel
{
    public private(set) array $fields = [];
    public private(set) array $searchable = [];
    public private(set) array $filterable = [];
    public private(set) array $sortable = [];
    public private(set) array $relations = [];
    public private(set) array $createRules = [];
    public private(set) array $updateRules = [];
    public private(set) array $actions = [];
    public private(set) array $createsRecord = [];
    public private(set) string $description = '';
    public private(set) ?Closure $scope = null;
    public private(set) ?Closure $defaults = null;
    public private(set) ?Closure $project = null;
    private bool $registered = false;

    private function editable(): void
    {
        if ($this->registered) {
            throw new \LogicException('A registered model definition cannot be changed.');
        }
    }

    public static function make(): self
    {
        return new self;
    }

    public function description(string $description): self
    {
        $this->editable();
        $this->description = trim($description);

        return $this;
    }

    public function fields(array $fields): self
    {
        $this->editable();
        $this->fields = self::names($fields);

        return $this;
    }

    public function searchable(array $columns): self
    {
        $this->editable();
        $this->searchable = self::names($columns);

        return $this;
    }

    public function filterable(array $columns): self
    {
        $this->editable();
        $this->filterable = self::names($columns);

        return $this;
    }

    public function sortable(array $columns): self
    {
        $this->editable();
        $this->sortable = self::names($columns);

        return $this;
    }

    public function relations(array $names): self
    {
        $this->editable();
        $this->relations = self::names($names);

        return $this;
    }

    public function scope(Closure $scope): self
    {
        $this->editable();
        $this->scope = $scope;

        return $this;
    }

    /** Format the allowlisted values, for example to strip links. */
    public function project(Closure $project): self
    {
        $this->editable();
        $this->project = $project;

        return $this;
    }

    public function creatable(array $rules, ?Closure $defaults = null): self
    {
        $this->editable();
        $this->createRules = $rules;
        $this->defaults = $defaults;

        return $this;
    }

    public function updatable(array $rules): self
    {
        $this->editable();
        $this->updateRules = $rules;

        return $this;
    }

    private static function names(array $names): array
    {
        foreach ($names as $name) {
            if (! is_string($name) || ! preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $name)) {
                throw new InvalidArgumentException('Invalid model field or relation.');
            }
        }

        return array_values(array_unique($names));
    }

    public function check(Model $model): void
    {
        $this->editable();
        $this->registered = true;
        $key = $model->getKeyName();
        $writes = [...array_keys($this->createRules), ...array_keys($this->updateRules)];
        if (! $this->scope || ! in_array($key, $this->fields, true)
            || array_diff([...$this->searchable, ...$this->sortable, ...$this->filterable, ...$writes], $this->fields)
            || in_array($key, $writes, true) || array_intersect($this->fields, $model->getHidden())
            || ($model->getVisible() && array_diff($this->fields, $model->getVisible()))
            || array_intersect($this->relations, $this->fields)) {
            throw new InvalidArgumentException('Check scope, key, visibility and allowed model fields.');
        }

        foreach ((new ReflectionClass($model))->getMethods() as $method) {
            $attribute = $method->getAttributes(AiAction::class)[0] ?? null;
            if ($attribute === null) {
                continue;
            }
            if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfParameters() !== 0
                || $method->getDeclaringClass()->name !== $model::class
                || in_array($method->name, ['create', 'update', 'delete', 'forceDelete', 'restore', 'view', 'viewAny', ...$this->relations], true)) {
                throw new InvalidArgumentException('Actions must be explicit, public, parameterless model methods.');
            }
            $action = $attribute->newInstance();
            $this->actions[$method->name] = $action->description;
            $this->createsRecord[$method->name] = $action->createsRecord;
        }
        foreach ($this->relations as $relation) {
            if (! method_exists($model, $relation)) {
                throw new InvalidArgumentException('Missing relationship.');
            }
            $method = new ReflectionMethod($model, $relation);
            $type = $method->getReturnType();
            if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters()
                || ! $type instanceof \ReflectionNamedType
                || ! is_a($type->getName(), \Illuminate\Database\Eloquent\Relations\Relation::class, true)) {
                throw new InvalidArgumentException('Declare a typed Eloquent relationship.');
            }
        }
    }
}
