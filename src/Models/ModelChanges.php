<?php

declare(strict_types=1);

namespace Hofmatic\AI\Models;

use Hofmatic\AI\Tools\ToolRejected;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Local only. Never register the approval handler as a worker tool. */
final readonly class ModelChanges
{
    private const TABLE = 'hofmatic_ai_proposals';

    public function __construct(private ModelRegistry $registry) {}

    /** @param array<string,list<string>> $allowed Frozen local task permissions, intersected with current permissions. */
    public function prepare(Authenticatable $actor, string $task, string $organization, array $allowed, array $changes): array
    {
        $rows = $this->review($actor, $allowed, $changes);
        $proposal = ['id' => (string) Str::uuid(), 'changes' => $rows];
        $digest = $this->digest($actor, $task, $organization, $proposal);
        DB::table(self::TABLE)->where('expires_at', '<=', now())->delete();
        DB::table(self::TABLE)->insert([
            'id' => $proposal['id'], 'digest' => $digest, 'expires_at' => now()->addMinutes(15),
        ]);

        return $proposal;
    }

    /** Call exclusively after an authenticated personal decision on this exact server-side preview. */
    public function applyApproved(Authenticatable $actor, string $task, string $organization, array $allowed, array $proposal): array
    {
        if (! is_string($proposal['id'] ?? null) || ! Str::isUuid($proposal['id'])) {
            throw new ToolRejected;
        }

        return DB::transaction(function () use ($actor, $task, $organization, $allowed, $proposal) {
            $digest = $this->digest($actor, $task, $organization, $proposal);
            $claimed = DB::table(self::TABLE)->where('id', $proposal['id'])->where('digest', $digest)
                ->where('expires_at', '>', now())->delete();
            if ($claimed !== 1) {
                throw new ToolRejected;
            }
            $rows = $this->review($actor, $allowed, array_column($proposal['changes'], 'input'), true);
            if ($rows !== $proposal['changes']) {
                throw new ToolRejected;
            }
            $saved = [];
            foreach ($rows as $row) {
                $change = $row['input'];
                $resource = $this->registry->resource($change['model']);
                $record = $this->candidate($resource, $actor, $change, true);
                if ($this->stamp($record) !== $row['version']) {
                    throw new ToolRejected;
                }
                if (isset($resource->config->actions[$change['action']])) {
                    $record = $record->{$change['action']}();
                    $creates = $resource->config->createsRecord[$change['action']];
                    if (! $record instanceof Model || $record::class !== $resource->class || ! $record->exists
                        || $record->getConnection() !== DB::connection()
                        || ($creates ? (! $record->wasRecentlyCreated || $record->getKey() === $change['id']) : $record->getKey() !== $change['id'])) {
                        throw new ToolRejected;
                    }
                } elseif (! $record->save()) {
                    throw new ToolRejected;
                }
                $saved[] = [$resource, $record->getKey(), $row];
            }

            return array_map(function ($item) use ($actor) {
                [$resource, $id, $row] = $item;
                $record = $resource->record($actor, $id, true);
                $actual = $resource->project($actor, $record);
                if ($row['after'] !== null) {
                    $preview = array_replace($row['before'] ?? [], $row['after']);
                    foreach ($preview as $field => $expected) {
                        if (! array_key_exists($field, $actual) || $actual[$field] !== $expected) {
                            throw new ToolRejected;
                        }
                    }
                    if ($row['before'] !== null && array_diff_key($actual, $preview)) {
                        throw new ToolRejected;
                    }
                } elseif ($this->stamp($record) === $row['version']) {
                    throw new ToolRejected;
                }

                return ['model' => $resource->name, 'record' => $actual];
            }, $saved);
        });
    }

    public function discard(array $proposal): void
    {
        if (! is_string($proposal['id'] ?? null) || ! Str::isUuid($proposal['id'])) {
            throw new ToolRejected;
        }
        DB::table(self::TABLE)->where('id', $proposal['id'])->delete();
    }

    private function digest(Authenticatable $actor, string $task, string $organization, array $proposal): string
    {
        if (trim($task) === '' || trim($organization) === '' || $actor->getAuthIdentifier() === null) {
            throw new ToolRejected;
        }

        return hash('sha256', json_encode([$actor::class, $actor->getAuthIdentifier(), $task, $organization, $proposal], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function review(Authenticatable $actor, array $allowed, array $changes, bool $lock = false): array
    {
        if (! array_is_list($changes) || ! $changes || count($changes) > 50
            || strlen(json_encode($changes, JSON_THROW_ON_ERROR)) > 100000) {
            throw new ToolRejected;
        }
        $rows = [];
        $seen = [];
        foreach ($changes as $change) {
            if (! is_array($change) || ! is_string($change['model'] ?? null) || ! is_string($change['action'] ?? null)
                || ! in_array($change['action'], $allowed[$change['model']] ?? [], true)) {
                throw new ToolRejected;
            }
            $resource = $this->registry->resource($change['model']);
            $record = $this->candidate($resource, $actor, $change, $lock);
            if ($record->exists) {
                $target = $resource->name.':'.$record->getKey();
                if (isset($seen[$target])) {
                    throw new ToolRejected;
                }
                $seen[$target] = true;
            }
            $after = null;
            if (! isset($resource->config->actions[$change['action']])) {
                $after = $resource->project($actor, $record);
                if (array_diff_key($change['values'], $after)) {
                    throw new ToolRejected;
                }
                if ($record->exists) {
                    $after = array_intersect_key($after, $record->getDirty());
                }
            }
            $rows[] = [
                'input' => $change,
                'description' => $resource->config->actions[$change['action']] ?? $change['action'],
                'before' => $record->exists ? $resource->project($actor, $resource->record($actor, $record->getKey(), $lock)) : null,
                'after' => $after,
                'version' => $this->stamp($record),
            ];
        }

        return $rows;
    }

    private function stamp(Model $record): string
    {
        return hash('sha256', serialize([$record->getRawOriginal(), $record->getAttributes()]));
    }

    private function candidate(ModelResource $resource, Authenticatable $actor, array $change, bool $lock): Model
    {
        $action = $change['action'];
        $create = $action === 'create';
        $custom = isset($resource->config->actions[$action]);
        $keys = ['model', 'action', ...($create ? [] : ['id']), ...($custom ? [] : ['values'])];
        if (array_diff(array_keys($change), $keys) || array_diff($keys, array_keys($change))
            || (! $custom && ! in_array($action, ['create', 'update'], true))) {
            throw new ToolRejected;
        }
        $record = $create ? new ($resource->class) : $resource->record($actor, $change['id'], $lock);
        if ($record->getConnection() !== DB::connection()) {
            throw new ToolRejected;
        }
        $resource->permit($actor, $action, $create ? null : $record);
        if ($custom) {
            if ($resource->config->createsRecord[$action]) {
                $resource->permit($actor, 'create');
            }
            return $record;
        }
        $rules = $create ? $resource->config->createRules : $resource->config->updateRules;
        $values = $change['values'];
        if (! $rules || ! is_array($values) || ! $values || array_diff_key($values, $rules)
            || array_filter($values, fn ($v) => ! is_scalar($v) && $v !== null)) {
            throw new ToolRejected;
        }
        $valid = Validator::make($values, $rules)->validate();
        if (array_diff_key($values, $valid)) {
            throw new ToolRejected;
        }
        if ($create && $resource->config->defaults) {
            $defaults = ($resource->config->defaults)($actor);
            if (! is_array($defaults) || array_intersect_key($defaults, $rules)) {
                throw new ToolRejected;
            }
            $record->forceFill($defaults);
        }
        foreach ($valid as $key => $value) {
            if (! $record->isFillable($key)) {
                throw new ToolRejected;
            }
            $record->setAttribute($key, $value);
        }
        if (! $create && ! $record->isDirty()) {
            throw new ToolRejected;
        }

        return $record;
    }
}
