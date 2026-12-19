# Tools en workers

[HofmaticAI Laravel SDK](../README.md#handleiding)

Laat HofmaticAI via een lokale worker een goedgekeurde bron lezen in je eigen applicatie.

## Een LocalTool implementeren

Een lokale tool beschrijft zijn invoer en uitvoer met `definition()`. Controleer de koppeling aan je eigen opdracht in `authorize()` en direct bij het lezen in `execute()`. De voorbeeldklasse gebruikt een eigen ProjectReader. Laat die service op de server de taak, gebruiker en bronversie controleren.

```php
use Hofmatic\AI\Tools\LocalTool;
use Hofmatic\AI\Tools\ToolCall;
use Hofmatic\AI\Tools\ToolDefinition;
use Hofmatic\AI\Tools\ToolRejected;

final class ProjectTitle implements LocalTool
{
    public function __construct(private ProjectReader $projects) {}

    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            name: 'project_title',
            description: 'Lees de titel van het geselecteerde project.',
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
        return $call->arguments === [] && $this->projects->mayRead($call);
    }

    public function execute(ToolCall $call): array
    {
        if (! $this->authorize($call)) {
            throw new ToolRejected;
        }

        return ['title' => $this->projects->readAuthorizedTitle($call)];
    }
}
```

> De huidige externe taakuitvoering ondersteunt leestools. Een voorstel om gegevens te wijzigen pas je pas na een afzonderlijk besluit in je eigen applicatie toe.

## De tool lokaal registreren

Registreer de instantie in de boot-methode van een Laravel-serviceprovider. Met `find()` controleer je de exacte combinatie van naam en versie. Bij een onbekende combinatie krijg je null terug. Bewaar de lokale koppeling aan de taak voordat de worker begint.

```php
use Hofmatic\AI\Tools\ToolRegistry;

$registry = app(ToolRegistry::class);
$registry->register(app(ProjectTitle::class));
$registered = $registry->find('project_title', '1');
```

## De definitie aanbieden

Registreer de definitie één keer per gewenste set met toolsets:write. Bewaar het teruggegeven ID. Geef bij `TaskRequest` dat ID als toolsetId en de toegestane namen als tools mee. Voor gebruik heb je toolsets:read nodig.

```php
$client = app(\Hofmatic\AI\Client::class);
$tool = app(ProjectTitle::class);
$set = $client->registerToolset(
    'Projecten',
    [$tool->definition()],
    'project-tools-v1',
);
```

## De tool selecteren

Vul de verwijzingen in vanuit de bevoegde gebruiker en de geselecteerde bron. Toon een eventuele goedkeuringsvraag vóór de eerste lezing. Een profiel beperkt de selectie verder tot de tools die het profiel toestaat.

```php
$request = new \Hofmatic\AI\Data\TaskRequest(
    reference: 'projecttitel-01',
    instruction: 'Lees de titel van het geselecteerde project.',
    subjectRef: $subjectRef,
    toolsetId: $set['id'],
    tools: ['project_title'],
    context: [
        'organization_ref' => $organizationRef,
        'reviewer_ref' => $reviewerRef,
        'module_ref' => $moduleRef,
        'source_ref' => $sourceRef,
        'source_version' => $sourceVersion,
    ],
);
```

## De lokale worker starten

Stel HOFMATIC_AI_WORKER_KEY in voor de worker. Gebruik voor de worker tool-calls:read, tool-calls:claim en tool-calls:complete. Voeg alleen indien nodig documentrechten toe. Start na goedkeuring een ophaalronde voor de betreffende taak. Vervang het voorbeeld-ID. Gebruik voor volgende rondes een achtergrondproces of de Laravel-scheduler.

```shell
php artisan hofmatic:work --task=VUL_HET_TAAK_ID_IN
```

> Gebruik voor bestandsoverdracht binnen een tool de client uit HofmaticAIServiceProvider::WORKER_CLIENT.

## De worker plannen

Gebruik in `routes/console.php` een begrensde ophaalronde wanneer de Laravel-scheduler actief is. Een ronde verwerkt standaard maximaal tien aanroepen. Gebruik `Worker::runOnce()` voor dezelfde taak vanuit eigen PHP-code.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('hofmatic:work --limit=10')
    ->everyMinute()
    ->withoutOverlapping();
```

> Bij herlevering blijft ToolCall::id gelijk. De claimId geldt alleen voor de actuele reservering. Controleer de bevoegdheid opnieuw bij elke uitvoering.

## De ingebouwde documenttool gebruiken

Als alternatief voor een eigen toolset gebruik je een lokale tool met de naam open_document en laat een beheerder je server als uitgever van persoonlijke beslisbewijzen koppelen. Gebruik als testdocument een projectplanning met de zin “De oplevering staat gepland voor 15 juni 2027.” Koppel het project en deze planning aan je opdracht. Vul de fictieve verwijzingen in vanuit de actuele gebruikerscontext. Bewaar de referentie en idempotentiesleutel bij je lokale opdracht. De sleutel voor deze opdracht heeft ook conversations:write en documents:read nodig. De verwerking kan AI-tegoed verbruiken.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\TaskRequest;

$client = app(Client::class);
$conversation = $client->post('conversations', [
    'title' => 'Opleverdatum van het project',
    'subject_ref' => 'proef-project-01',
], 'gesprek-project-01');

$request = new TaskRequest(
    reference: 'opleverdatum-01',
    instruction: 'Zoek de geplande opleverdatum op in de projectplanning en vermeld de passage waarin die datum staat.',
    subjectRef: 'proef-project-01',
    conversationId: $conversation['id'],
    tools: ['open_document'],
    context: [
        'organization_ref' => 'proef-organisatie',
        'reviewer_ref' => 'proef-beoordelaar',
        'module_ref' => 'proef-module',
        'source_ref' => 'proef-planning-01',
        'source_version' => 'v1',
        'source_label' => 'Projectplanning',
    ],
);
$task = $client->startTask($request, 'opleverdatum-01');
```

## Een beschermd antwoord ophalen

Laat je vertrouwde server voor een beschermd resultaat een persoonlijk DecisionProof uitgeven voor de actuele beoordelaar. Bind het bewijs aan read_result en het resultaat-ID. Geef het mee aan Client::result. Bekijk de open punten en controleer of de aangehaalde passage de opleverdatum van 15 juni 2027 bevestigt. Beslis apart of je de datum overneemt in je applicatie.

```php
$task = $client->task($task->id);
if ($task->status === 'completed' && $task->resultId !== null) {
    $readProof = $trustedIssuer->forResultRead($reviewer, $task->resultId);
    $result = $client->result($task->resultId, $readProof);
}
```

> De voorbeeldmethode forResultRead staat voor de bewijsuitgifte van je eigen applicatie. Haal de ingelogde beoordelaar en diens actuele bevoegdheid op in die serverroute.

[Volgende hoofdstuk · Foutafhandeling →](fouten.md)
