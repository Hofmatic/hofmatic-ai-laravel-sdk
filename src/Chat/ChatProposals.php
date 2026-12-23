<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Hofmatic\AI\Models\ModelChanges;
use Hofmatic\AI\Models\ModelRegistry;
use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolRegistry;
use Hofmatic\AI\Tools\ToolRejected;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;

/** Only an authenticated choice on the server-held preview can enter this path. */
final readonly class ChatProposals
{
    public function __construct(private ModelChanges $changes, private ModelRegistry $models, private ToolRegistry $registry) {}

    private function allowed(Authenticatable $actor, array $thread): array
    {
        $current = $this->models->operations($actor);
        $allowed = [];
        foreach ($thread['models'] as $name => $operations) {
            $allowed[$name] = array_intersect($operations, $current[$name] ?? []);
        }

        return $allowed;
    }

    private function call(array $thread, array $proposal): ToolCall
    {
        $name = $proposal['tool'] ?? null;
        if (! is_string($name) || ! isset($thread['effects'][$name]) || ! is_array($proposal['arguments'] ?? null)) {
            throw new ToolRejected;
        }
        $id = hash('sha256', $thread['task'].'|'.$thread['binding']);

        return new ToolCall($id, $thread['task'], $thread['reference'], $thread['subject'], $name, $thread['tools'][$name],
            $id, $proposal['arguments'], now()->toDateTimeImmutable()->modify('+15 minutes'), $thread['conversation']);
    }

    private function tool(ToolCall $call, array $thread): LocalTool
    {
        $tool = $this->registry->find($call->name, $call->version);
        if (! $tool || $tool->definition()->effect !== $thread['effects'][$call->name]
            || ! ChatBinding::actor($call) || ! $tool->authorize($call)) {
            throw new ToolRejected;
        }

        return $tool;
    }

    public function preview(Authenticatable $actor, ChatPermissions $access, array &$thread, array $proposal): void
    {
        abort_unless($access->allows('decide'), 403);
        if (isset($proposal['changes']) && ! isset($proposal['tool']) && is_array($proposal['changes'])) {
            $pending = $this->changes->prepare($actor, $thread['task'], $access->workspace(), $this->allowed($actor, $thread), $proposal['changes']);
            $rows = [];
            foreach ($pending['changes'] as $index => $row) {
                $input = $row['input'];
                $rows[] = ['id' => (string) $index, 'label' => $input['model'].' '.($input['id'] ?? '').' · '.$row['description'],
                    'before' => self::describe($row['before'] ?? []), 'after' => self::describe($row['after'] ?? [])];
            }
            $thread['local'] = ['model' => $pending];
        } else {
            if (isset($proposal['changes'])) {
                throw new ToolRejected;
            }
            $call = $this->call($thread, $proposal);
            $definition = $this->tool($call, $thread)->definition();
            $rows = [['id' => '0', 'label' => $definition->description, 'before' => '', 'after' => self::describe($call->arguments)]];
            $thread['local'] = ['tool' => $proposal];
        }
        $thread['local']['until'] = time() + 900;
        $thread['decision'] = ['label' => 'Voorstel controleren', 'changes' => $rows, 'all' => true, 'choices' => [
            ['id' => 'accept', 'label' => 'Goedkeuren en uitvoeren'], ['id' => 'deny', 'label' => 'Afwijzen'],
        ]];
    }

    public static function describe(array $input): string
    {
        $parts = [];
        foreach ($input as $key => $value) {
            $parts[] = $key.' · '.(is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return implode("\n", $parts);
    }

    public function resolve(Authenticatable $actor, ChatPermissions $access, array $thread, string $choice): array
    {
        abort_unless($access->allows('decide') && in_array($choice, ['accept', 'deny'], true), 403);
        $key = 'hofmatic:outcome:'.hash('sha256', $thread['task'].'|'.$thread['binding']);
        if ($prior = Cache::get($key)) {
            $prior = json_decode(decrypt($prior, false), true, flags: JSON_THROW_ON_ERROR);
            abort_unless($prior['choice'] === $choice, 409);

            return $prior;
        }
        $local = $thread['local'];
        abort_unless($local['until'] > time(), 410);
        $receipt = ['choice' => $choice];
        if ($choice === 'deny') {
            if (isset($local['model'])) {
                $this->changes->discard($local['model']);
            }
        } elseif (isset($local['model'])) {
            $saved = $this->changes->applyApproved($actor, $thread['task'], $access->workspace(), $this->allowed($actor, $thread), $local['model']);
            $receipt['count'] = count($saved);
            foreach ($saved as $item) {
                $resource = $this->models->resource($item['model']);
                $receipt['records'][] = [$item['model'], $item['record'][(new ($resource->class))->getKeyName()] ?? null];
            }
        } else {
            $call = $this->call($thread, $local['tool']);
            $receipt['result'] = $this->tool($call, $thread)->execute($call);
        }
        if (strlen(json_encode($receipt, JSON_THROW_ON_ERROR)) > 900) {
            $receipt = ['choice' => $choice, 'count' => $receipt['count'] ?? 1, 'details' => 'Controleer het resultaat via de bijbehorende leestool.'];
        }
        Cache::put($key, encrypt(json_encode($receipt, JSON_THROW_ON_ERROR), false), now()->addDay());

        return $receipt;
    }
}
