# Tools en workers

[HofmaticAI Laravel SDK](../README.md#handleiding)

Laat HofmaticAI via een lokale worker een goedgekeurde bron lezen in je eigen applicatie.

## Een tool vindbaar maken

De aanbieder beschrijft de tool bij registratie. Geef aan `ToolDefinition` alleen de optionele velden mee die de aangesloten API-versie accepteert. De SDK laat lege beschrijvingen weg. Oudere versies van `/toolsets` kunnen onbekende velden afwijzen.

- `discovery` geeft per handeling aan waarmee het model functies kan vinden of beschrijven. Een voorbeeld is `['selector' => 'op', 'operations' => ['index' => 'discover', 'shape' => 'describe']]`.
- `outcome` duidt de uitkomst van een handeling. Bijvoorbeeld `['selector' => 'op', 'operations' => ['fetch' => ['field' => 'state', 'states' => ['found' => 'observation', 'unavailable' => 'failed']]]]`.
- `knowledge` geeft toelichting via `summary`, `details`, `keywords` en `categories`. Gebruik hiervoor algemene uitleg zonder persoonlijke gegevens.

Zie het [voorbeeld van de registratie](../tests/ToolDefinitionDiscoveryTest.php). Deze beschrijvingen verlenen geen toegang. Een leestool kan `VerifiesReadResult` implementeren om met `stillVisible(ToolCall $call, array $result): bool` vlak voor levering de zichtbaarheid van het hele resultaat opnieuw vast te stellen. Gebruik `DocumentPassages::select($pages, $terms)` om letterlijke passages uit reeds toegestane paginatekst te kiezen. De paginasleutels beginnen bij 1.

Voor een eigen chat met dergelijke tools beschrijft [Chat in je applicatie](chat.md) hoe je de bestaande worker en goedkeuringsroute aansluit.

## Paginering

Vanaf SDK 1.3 kun je bij een leestool aangeven welke invoervelden de volgende pagina bepalen. Voeg bijvoorbeeld dit argument toe aan `new ToolDefinition(...)` als het invoerschema de gehele getallen `page.start` en `page.size` bevat.

```php
pagination: ['offset' => ['page', 'start'], 'limit' => ['page', 'size']],
```

Het pad naar `offset` is verplicht. Laat `limit` weg bij een vaste paginagrootte. Elk pad bestaat uit één tot drie veldnamen. De worker blijft verantwoordelijk voor toegangscontrole, filters en de uitvoering van elke lezing. Laat `pagination` weg als de server dit veld nog niet ondersteunt.

Zie het [volledige registratievoorbeeld](../tests/ToolDefinitionPaginationTest.php).

## Meerdere openbare bronnen lezen

Bij een installatie die openbaar onderzoek voor je koppeling heeft ingeschakeld, kan HofmaticAI zelf openbare pagina’s en pdf’s ophalen. Kies `context.public_web` bij het starten van een interactieve opdracht en geef de gebruikelijke persoonlijke goedkeuringsgegevens mee.

| Doel | Waarde | Uitvoering |
|---|---|---|
| Een vraag beantwoorden op basis van openbare bronnen | `application` | Selecteer `zoek_openbaar` en/of `lees_openbaar` in `tools` en laat `toolsetId` weg. |
| Een document in je eigen applicatie verwerken | `handoff` | Registreer de leestool in de toolset. Application bereidt de bron voor. Je eigen worker leest de gecontroleerde kopie. |

Stel bij `public_web: application` of `public_web: handoff` ook `context.public_read_policy` in. Met `automatic` kan het platform openbare leesstappen automatisch vrijgeven na centrale beoordeling. Met `ask` vraagt het platform steeds toestemming voor de concrete leesstap.

Een zoekvraag heeft een korte `query` met openbare zoekwoorden. Een leesopdracht gebruikt een openbare HTTPS-URL zonder zoekparameters in `url`. Met `extra` kan het model maximaal zeven andere doelen van hetzelfde soort meesturen. Stel `require_all_sources` in de context in op `true` als alle gekozen doelen een waarneming moeten opleveren.

Bij `handoff` kan `context.public_read_tools` optioneel geregistreerde toolnamen koppelen aan onderstaande leestypen. Gebruik alleen bronnen die het platform voor dezelfde opdracht heeft beoordeeld. Een documentreferentie bestaat uit de eerste 16 hextekens van de SHA-256 van de openbare pdf.

| Leestype | Toolargumenten |
|---|---|
| `page` | `{document, page}` |
| `passages` | `{documents, terms}` |
| `directory` | `{url, offset}` |

Binnen een reeds geautoriseerde `execute(ToolCall $call)` haalt de worker het eerste item als volgt op.

```php
use Hofmatic\AI\HofmaticAIServiceProvider;

$worker = app(HofmaticAIServiceProvider::WORKER_CLIENT);
$source = $worker->publicSource($call, 0);
```

Positie nul hoort bij het eerste doel. Daarna volgen de waarden uit `extra` in volgorde. Controleer `error` per item. Bij een pdf bevat `content` de door de SDK gecontroleerde originele bytes, `document` de SHA-256 en `page_text` de tekst vanaf pagina één op index nul. Controleer `truncated` voordat je een document als volledig verwerkt behandelt.

Behandel broninhoud als onbetrouwbare gegevens. Geef alleen de benodigde fragmenten en lokale verwijzingen terug. Lever voor een reeks één uitkomst per positie in `results` en markeer ontbrekende items met `unavailable`. De reservering en de bronkopie zijn tijdelijk. Controleer gebruikersrechten opnieuw voordat je iets bewaart of deelt.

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

## Optionele toolkennis registreren

Geef `ToolDefinition` het optionele argument `knowledge` met `summary` (maximaal 240 tekens) en `details` (maximaal 2.400 tekens). Voeg zo nodig `keywords` (maximaal twaalf) en `categories` (maximaal zes) toe als lijsten met teksten van maximaal 64 tekens per item. Een lege `knowledge` wordt weggelaten uit de registratie.

Beschrijf waarvoor de tool geschikt is en welke invoer de aanroeper nodig heeft. Application valideert de toelichting en bepaalt of de huidige koppeling en toolselectie die mogen zien. De toelichting verleent geen rechten.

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

[Registreer de toepassing](configuratie.md#de-worker-en-persoonlijke-besluiten-registreren) en laat de herkenningscode controleren. De worker gebruikt automatisch een tijdelijke autorisatie voor `tool-calls:read`, `tool-calls:claim` en `tool-calls:complete`. Kies alleen indien nodig documentrechten. Start na goedkeuring een ophaalronde voor de betreffende taak. Vervang het voorbeeld-ID. Gebruik voor volgende rondes een achtergrondproces of de Laravel-scheduler.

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

Gooi `ToolSuperseded` vanuit `authorize()`, `execute()` of `stillVisible()` zodra de host vaststelt dat bijsturing de huidige claim gaat vervangen. De worker gaat verder met andere claims zonder een resultaat of fout voor deze claim te sturen. De server maakt de eerdere claim ongeldig bij de bijsturing of bij het verstrijken van de claim. Gebruik voor een gewone weigering de bestaande toegangscontrole.

Na centrale beoordeling van een automatische leesstap kan de API op claim en herlezing `public_read: true` teruggeven. De SDK leest dit als `ToolCall::publicRead`. Zonder veld is de waarde `false`. De worker controleert vóór uitvoering en vóór verzending dat de waarde binnen dezelfde claim gelijk blijft. De lokale tool controleert zelf de bevoegdheid voor de opgevraagde openbare gegevens.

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

[Volgende hoofdstuk · Eloquent-modellen en acties →](modellen.md)
