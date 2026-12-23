<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

use BackedEnum;
use DateTimeInterface;
use Hofmatic\AI\Tools\ToolRejected;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Gate;

/** One registered Eloquent model and its explicit, bounded read contract. */
final readonly class ModelResource
{
    public function __construct(
        public string $name,
        public string $class,
        public AiModel $config,
        private ModelRegistry $registry,
    ) {}

    public function permit(Authenticatable $actor, string $ability, ?Model $record = null): void
    {
        $gate = Gate::forUser($actor);
        $policy = $gate->getPolicyFor($this->class);
        if (! $policy || ! method_exists($policy, $ability) || ! $gate->allows($ability, $record ?? $this->class)) {
            throw new ToolRejected;
        }
    }

    private function query(Authenticatable $actor): Builder
    {
        $this->permit($actor, 'viewAny');
        // Keep the entire visibility query independent of the requested ID, filters and relation.
        // An OR in the application scope can never widen one of those selections.
        $visible = $this->class::query();
        if (($this->config->scope)($visible, $actor) !== $visible) {
            throw new ToolRejected;
        }
        $key = $visible->getModel()->getQualifiedKeyName();

        return $this->class::query()->whereIn($key, $visible->select($key));
    }

    public function record(Authenticatable $actor, mixed $id, bool $lock = false): Model
    {
        $query = $this->query($actor);
        $integer = $query->getModel()->getKeyType() === 'int';
        if ($integer ? (! is_int($id) || $id < 1) : (! is_string($id) || trim($id) === '' || strlen($id) > 160)) {
            throw new ToolRejected;
        }
        $record = $query->when($lock, fn ($q) => $q->lockForUpdate())->find($id);
        if (! $record || $record->getKey() !== $id) {
            throw new ToolRejected;
        }
        $this->permit($actor, 'view', $record);

        return $record;
    }

    public function project(Authenticatable $actor, Model $record): array
    {
        if ($record::class !== $this->class) {
            throw new ToolRejected;
        }
        $this->permit($actor, $record->exists ? 'view' : 'create', $record->exists ? $record : null);
        $values = [];
        foreach ($this->config->fields as $field) {
            if (! $record->exists && ! array_key_exists($field, $record->getAttributes())) {
                continue;
            }
            if (! array_key_exists($field, $record->getAttributes()) || in_array($field, $record->getHidden(), true)
                || ($record->getVisible() && ! in_array($field, $record->getVisible(), true))) {
                throw new ToolRejected;
            }
            $value = $record->getAttribute($field);
            $values[$field] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
                $value === null, is_scalar($value) => $value,
                default => throw new ToolRejected,
            };
        }
        if ($this->config->project) {
            $values = ($this->config->project)($values, $actor);
            if (! is_array($values) || array_diff(array_keys($values), $this->config->fields)
                || array_filter($values, fn ($v) => ! is_scalar($v) && $v !== null)) {
                throw new ToolRejected;
            }
        }

        return $values;
    }

    public function filterType(string $field): string
    {
        return match ((new ($this->class))->getCasts()[$field] ?? '') {
            'int', 'integer' => 'integer',
            'bool', 'boolean' => 'boolean',
            default => 'string',
        };
    }

    public function detail(Authenticatable $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['id', 'relation', 'offset'])) {
            throw new ToolRejected;
        }
        $record = $this->record($actor, $input['id'] ?? null);
        $values = $this->project($actor, $record);
        if (array_key_exists('relation', $input)) {
            $name = $input['relation'];
            if (! in_array($name, $this->config->relations, true)) {
                throw new ToolRejected;
            }
            $relation = $record->{$name}();
            if (! $relation instanceof BelongsTo && ! $relation instanceof HasMany && ! $relation instanceof HasOne) {
                throw new ToolRejected;
            }
            $related = $relation->getRelated();
            $target = $this->registry->forClass($related::class);
            $query = $target->query($actor);
            if ($record->getConnection() !== $related->getConnection()) {
                throw new ToolRejected;
            }
            $key = $related->getQualifiedKeyName();
            $query->whereIn($key, $relation->getQuery()->select($key));
            $values[$name] = $target->page($actor, $query, $input['offset'] ?? 0, $relation instanceof HasOne ? 1 : 25);
        } elseif (array_key_exists('offset', $input)) {
            throw new ToolRejected;
        }

        return $values;
    }

    public function listing(Authenticatable $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['query', 'filter', 'sort', 'direction', 'offset'])
            || in_array(null, $input, true)) {
            throw new ToolRejected;
        }
        $query = $this->query($actor);
        $filters = $input['filter'] ?? [];
        if (! is_array($filters) || array_diff(array_keys($filters), $this->config->filterable)) {
            throw new ToolRejected;
        }
        foreach ($filters as $field => $value) {
            if (gettype($value) !== $this->filterType($field) || mb_strlen((string) $value) > 256) {
                throw new ToolRejected;
            }
            $query->where($query->qualifyColumn($field), '=', $value);
        }
        if (isset($input['query'])) {
            if (! $this->config->searchable || ! is_string($input['query']) || mb_strlen($input['query']) > 100) {
                throw new ToolRejected;
            }
            $term = strtr(trim($input['query']), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->where(function (Builder $q) use ($term) {
                foreach ($this->config->searchable as $field) {
                    $column = $q->getQuery()->getGrammar()->wrap($q->qualifyColumn($field));
                    $q->orWhereRaw("lower($column) like lower(?) escape '!'", ['%'.$term.'%']);
                }
            });
        }
        if (isset($input['sort']) || isset($input['direction'])) {
            $sort = $input['sort'] ?? null;
            $direction = $input['direction'] ?? 'asc';
            if (! in_array($sort, $this->config->sortable, true) || ! in_array($direction, ['asc', 'desc'], true)) {
                throw new ToolRejected;
            }
            $query->orderBy($query->qualifyColumn($sort), $direction);
        }

        return $this->page($actor, $query, $input['offset'] ?? 0, 25);
    }

    private function page(Authenticatable $actor, Builder $query, mixed $offset, int $size): array
    {
        if (! is_int($offset) || $offset < 0 || $offset > 100000 || ($size === 1 && $offset !== 0)) {
            throw new ToolRejected;
        }
        $rows = $query->orderBy($query->getModel()->getQualifiedKeyName())->offset($offset)->limit($size + 1)->get();
        $items = [];
        foreach ($rows as $record) {
            if (count($items) < $size) {
                $items[] = $this->project($actor, $record);
            } else {
                $this->permit($actor, 'view', $record);
            }
        }

        return ['items' => $items, 'next_offset' => $rows->count() > $size && $size > 1 ? $offset + $size : null];
    }
}
