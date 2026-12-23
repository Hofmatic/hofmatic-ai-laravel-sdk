<?php

declare(strict_types=1);

namespace Hofmatic\AI\Console;

use Hofmatic\AI\Models\AiAction;
use Hofmatic\AI\Models\HasHofmaticAI;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Finder\Finder;

final class Discover extends Command
{
    protected $signature = 'hofmatic:discover';
    protected $description = 'Suggest local Eloquent integrations without registering or publishing them';

    public function handle(): int
    {
        $this->info('Lokale suggesties. Er worden geen modellen geregistreerd of gegevens verstuurd.');
        if (! is_dir(app_path('Models'))) {
            $this->line('Geen map app/Models gevonden.');

            return self::SUCCESS;
        }
        foreach ((new Finder)->files()->in(app_path('Models'))->name('*.php')->sortByName() as $file) {
            $class = app()->getNamespace().'Models\\'.str_replace(['/', '\\'], '\\', substr($file->getRelativePathname(), 0, -4));
            if (! is_subclass_of($class, Model::class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }
            $relations = $actions = [];
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->name !== $class) {
                    continue;
                }
                $type = $method->getReturnType();
                if ($type instanceof ReflectionNamedType && is_a($type->getName(), Relation::class, true)) {
                    $relations[] = $method->name;
                }
                if ($method->getAttributes(AiAction::class)) {
                    $actions[] = $method->name;
                }
            }
            $policy = Gate::getPolicyFor($class);
            $this->newLine();
            $this->line($class.' · '.($policy ? $policy::class : 'policy ontbreekt'));
            $this->line('Relaties controleren: '.(implode(', ', $relations) ?: '—'));
            $this->line('Acties controleren: '.(implode(', ', $actions) ?: '—'));
            if (! in_array(HasHofmaticAI::class, class_uses_recursive($class), true)) {
                $this->line('Voeg eerst HasHofmaticAI toe en kies velden en een bereik in hofmaticAI().');
            }
            $this->line("Na controle: \\".$class."::registerHofmaticAI('".Str::snake($reflection->getShortName())."');");
        }

        return self::SUCCESS;
    }
}
