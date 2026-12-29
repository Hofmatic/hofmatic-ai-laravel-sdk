# Eloquent-modellen en acties

[HofmaticAI Laravel SDK](../README.md#handleiding)

Koppel een Eloquent-model aan HofmaticAI. Begin met een leesbare projectenlijst en breid die uit met wijzigingen die een gebruiker eerst goedkeurt.

## Modellen in je project vinden

Vanaf versie 1.1 bekijk je met `hofmatic:discover` welke modellen, relaties, policies en gemarkeerde acties beschikbaar zijn in `app/Models`. Het commando toont suggesties. Je kiest zelf wat je registreert.

```shell
php artisan hofmatic:discover
```

## Een model beschikbaar maken

Neem een project met een titel en een organisatie. Gebruik `HasHofmaticAI` en kies de velden die HofmaticAI mag terugkrijgen, inclusief de primaire sleutel. `scope()` bepaalt welke projecten in beeld komen. Retourneer dezelfde query. Gebruik de organisatie van de lokaal gecontroleerde gebruiker.

```php
namespace App\Models;

use App\Models\User;
use Hofmatic\AI\Models\AiModel;
use Hofmatic\AI\Models\HasHofmaticAI;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    use HasHofmaticAI;

    protected $fillable = ['title'];

    public function hofmaticAI(): AiModel
    {
        return AiModel::make()
            ->description('Projecten van de huidige organisatie')
            ->fields(['id', 'title'])
            ->searchable(['title'])
            ->sortable(['title'])
            ->scope(fn (Builder $query, User $user) =>
                $query->where('organization_id', $user->organization_id)
            );
    }
}
```

> Dit voorbeeld gaat uit van één actieve organisatie per gebruiker. Controleer het lidmaatschap bij elke aanvraag. Velden uit `hidden`, samengestelde waarden en velden buiten de selectie blijven afgeschermd.

## De policy toepassen

Laravel moet een policy met `viewAny` en `view` kunnen vinden. Gebruik de bestaande rechten van je applicatie. Zonder de vereiste policy of methode weigert de SDK de aanvraag. Voeg voor schrijven ook `create`, `update` of een methode met de naam van de eigen actie toe.

```php
namespace App\Policies;

use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->organization_id !== null && $user->can_read_projects;
    }

    public function view(User $user, Project $project): bool
    {
        return $this->viewAny($user)
            && $user->organization_id === $project->organization_id;
    }
}
```

## De worker aan de juiste gebruiker koppelen

Registreer het model in `boot()` van je serviceprovider. De SDK maakt `project_list` en `project_get` in de bestaande `ToolRegistry`. Geef met `resolveUsing()` één lokale controle voor je modeltools op. Zonder geldige koppeling blijft de worker gesloten.

```php
use App\Models\Project;
use App\Services\TaskAccess;
use Hofmatic\AI\Models\ModelRegistry;
use Hofmatic\AI\Tools\ToolCall;

public function boot(ModelRegistry $models): void
{
    Project::registerHofmaticAI('project');

    $models->resolveUsing(
        fn (ToolCall $call) => app(TaskAccess::class)->authorizedUser($call)
    );
}
```

> Schrijf `TaskAccess` zelf. Zoek de actieve lokale opdracht op aan de hand van taak-ID, referentie en onderwerp. Controleer koppeling, organisatie, opdrachtstatus, gebruiker, exacte tool, argumenten en toestemming opnieuw. Retourneer de actuele gebruiker of `null`. Neem geen gebruikers-ID over uit de invoer van het model.

## De leestools aan een opdracht toevoegen

Registreer de definities eenmalig per versie met `toolsets:write`. Gebruik de ontvangen `id` als `toolsetId` en de toegestane namen als `tools` in `TaskRequest`. De taak heeft `toolsets:read` nodig. Koppel de opdracht aan de lokale gebruiker voordat de worker begint. Volg de [registratiestappen](configuratie.md#de-worker-en-persoonlijke-besluiten-registreren) voor de worker en [Goedkeuringen](goedkeuringen.md) voor het persoonlijke besluit.

```php
$models = app(\Hofmatic\AI\Models\ModelRegistry::class);
$definitions = $models->definitions('project');
$set = app(\Hofmatic\AI\Client::class)->registerToolset(
    'Projecten',
    $definitions,
    'project-tools-'.$definitions[0]->version.'-'.$definitions[1]->version,
);

$toolsetId = $set['id'];
$tools = array_column($definitions, 'name');
```

## Zoeken, filteren en relaties

Een lijst bevat maximaal 25 resultaten en een `next_offset`. Gebruik `query` voor een letterlijke zoekterm, `sort` met `direction` voor de volgorde en `filter` voor exacte waarden op `filterable()`-velden. Een integer- of booleancast bepaalt het invoertype. Voeg met `relations(['tasks'])` een getypeerde `HasMany`, `HasOne` of `BelongsTo` toe. Registreer ook het doelmodel met een eigen bereik en policy. Vraag één relatie tegelijk op met `relation` in de detailtool.

```php
$projects = app(\Hofmatic\AI\Models\ModelRegistry::class)
    ->resource('project');

$page = $projects->listing($user, [
    'query' => 'website', 'sort' => 'title', 'direction' => 'asc',
]);

if ($page['items']) {
    $project = $projects->detail($user, ['id' => $page['items'][0]['id']]);
}
```

> Dit lokale voorbeeld test het bereik en de policy met een eigen gebruiker. De opdrachtbinding en persoonlijke toestemming voor een externe aanvraag controleer je afzonderlijk.

## Schrijven inschakelen

Publiceer de migratie één keer als je voorstellen wilt verwerken. De tabel bewaart een identificatie, een controlewaarde en een vervaltijd. Het voorstel zelf bewaar je in je eigen applicatie. Gebruik voor alle betrokken modellen de standaarddatabaseverbinding.

```shell
php artisan vendor:publish --tag=hofmatic-ai-models
php artisan migrate
```

## Bepalen welke wijzigingen zijn toegestaan

Voeg de volgende methoden toe aan de keten in `hofmaticAI()`. Kies per handeling invoervelden en Laravel-validatieregels. De velden moeten ook in `fields()` en in de schrijfbare velden van het model staan. Zet de organisatie op de server. Gebruik voor `ProjectPolicy::create` en `update` je eigen schrijfrechten.

```php
->creatable(
    ['title' => 'required|string|max:120'],
    fn (User $user) => ['organization_id' => $user->organization_id],
)
->updatable(['title' => 'required|string|max:120'])
```

## Een eigen actie toevoegen

Zet `AiAction` op een publieke modelmethode zonder parameters en voeg de gelijknamige policymethode toe. De actie moet het opgeslagen model teruggeven. Een actie die een nieuw exemplaar maakt vereist `createsRecord: true` en de bevoegdheid `create`. Houd externe effecten zoals e-mail buiten de transactie tot na de commit.

```php
#[\Hofmatic\AI\Models\AiAction('Project archiveren')]
public function archive(): self
{
    $this->archived_at = now();
    $this->saveOrFail();

    return $this;
}
```

> Dit voorbeeld veronderstelt een kolom `archived_at`. Beschrijf het effect precies. Een eigen actie wordt pas na goedkeuring uitgevoerd.

## Een voorstel voorbereiden

Voeg `$models->proposalInstructions($allowed)` toe aan je interactieve agentprofiel. Gebruik voor `$allowed` dezelfde lijst als bij `prepare()`. Lees `proposal.changes` uit het voorstel en geef maximaal 50 regels aan `prepare()`. Kies de toegestane acties op de server uit de oorspronkelijke taakrechten en de huidige rechten. Bind het voorstel aan de lokale gebruiker, opdracht en organisatie. Toon de beschrijving, het doel en de berekende waarden `before` en `after`. Voor een eigen actie beschrijft de tekst het effect.

```php
$changes = app(\Hofmatic\AI\Models\ModelChanges::class);
$allowed = ['project' => ['update']];

$preview = $changes->prepare($user, $taskId, $organizationRef, $allowed, [
    ['model' => 'project', 'action' => 'update', 'id' => 42,
        'values' => ['title' => 'Website verbeteren']],
]);
```

> Gebruik voor `create` alleen model, action en values. Geef voor een eigen actie model, action en id mee. Iedere bestaande rij mag één keer voorkomen.

## Een persoonlijk besluit verwerken

Laat de gebruiker het volledige voorstel beoordelen. Haal in de beveiligde besluitroute de actuele gebruiker, bevoegdheden en het exacte bewaarde voorstel opnieuw op. Verwerk alleen een persoonlijk besluit voor deze versie. Bij weigeren, annuleren of vervangen gebruik je `discard()`. Voor een andere selectie maak je een nieuw voorstel.

```php
if ($approved) {
    $saved = $changes->applyApproved(
        $user, $taskId, $organizationRef, $allowed, $preview,
    );
} else {
    $changes->discard($preview);
}
```

> De variabele `$approved` komt uit je gecontroleerde besluitroute. Laat het model of een worker deze methode nooit aanroepen. Het voorstel vervalt na 15 minuten. Een geweigerde regel, gewijzigde bron of fout bij teruglezen draait de volledige transactie terug. Bewaar het teruggelezen resultaat bij de opdracht en stuur pas daarna de uitkomst naar HofmaticAI.

[Volgende hoofdstuk · Foutafhandeling →](fouten.md)
