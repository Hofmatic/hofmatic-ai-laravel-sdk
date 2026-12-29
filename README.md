<p align="center">
  <a href="https://docs.hofmatic.com/hofmatic-ai/laravel-sdk">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="docs/assets/hofmatic-wordmark-paper.svg">
      <img src="docs/assets/hofmatic-wordmark-ink.png" width="188" alt="Hofmatic">
    </picture>
  </a>
</p>

<h1 align="center">HofmaticAI Laravel SDK</h1>

<p align="center">
  Start AI-opdrachten vanuit Laravel, volg de voortgang en haal het resultaat op.<br>
  Koppel je eigen tools en laat gebruikers beslissen welke documenten HofmaticAI mag lezen.
</p>

<p align="center">
  <a href="https://docs.hofmatic.com/hofmatic-ai/laravel-sdk"><strong>Hofmatic Docs</strong></a> &nbsp;·&nbsp;
  <a href="https://github.com/Hofmatic/hofmatic-ai-laravel-sdk/blob/main/docs/quickstart.md">GitHub-quickstart</a> &nbsp;·&nbsp;
  <a href="#handleiding">Inhoud</a>
</p>

<p align="center">
  <a href="CHANGELOG.md"><code>v1.2.0</code></a> &nbsp; <code>PHP ^8.4</code> &nbsp; <code>Laravel 13</code> &nbsp; <code>API v1</code> &nbsp; <a href="LICENSE"><code>MIT</code></a>
</p>

## Installatie

Installeer de SDK via [Packagist](https://packagist.org/packages/hofmatic/ai-laravel) in de hoofdmap van je Laravel 13-project. Je hebt PHP `^8.4` nodig.

```shell
composer require hofmatic/ai-laravel
```

Laravel registreert de [serviceprovider](src/HofmaticAIServiceProvider.php) automatisch. Bekijk de geïnstalleerde versie met `composer show hofmatic/ai-laravel` en neem `composer.lock` op in je versiebeheer.

### Je installatie verbinden

Kopieer het API-adres uit je HofmaticAI-abonnement in het klantenpaneel. Kies bij **API-sleutels → Toevoegen** het profiel **Basis** voor losse opdrachten of **Chat met eigen tools** voor de interactieve Laravel-chat. De sleutel wordt één keer getoond.

Zet deze twee waarden op je server. Voor lokale ontwikkeling kun je je eigen `.env` gebruiken. Bewaar sleutels buiten je repository en je frontend.

```dotenv
HOFMATIC_AI_URL=https://voorbeeld.hofmaticapp.com
HOFMATIC_AI_KEY=vervang-door-je-sleutel
```

De SDK voegt `/api/v1` toe. Controleer het installatie-ID, de omgeving en de rechten met het volgende commando. Deze controle kost geen AI-tegoed.

```shell
php artisan hofmatic:check
```

Zie je lokaal nog de oude instellingen? Voer dan `php artisan config:clear` uit en probeer het opnieuw.

### Chat en eigen tools aansluiten

Gebruik de primaire sleutel van **Chat met eigen tools**, PHP Sodium en een blijvende Laravel-`APP_KEY`. De [registratie](docs/configuratie.md#de-worker-en-persoonlijke-besluiten-registreren) verbindt de worker met dezelfde toepassing.

```shell
php artisan migrate
php artisan hofmatic-ai:setup
```

Laat een beheerder bij **API-sleutels** de lijst vernieuwen en de toepassingsnaam en 16 tekens van de herkenningscode vergelijken met de uitvoer op je server. Na goedkeuring voer je `php artisan hofmatic-ai:setup` opnieuw uit. De SDK bewaart de registratie versleuteld in de database en vernieuwt de workerautorisatie automatisch. Een losse tekstopdracht kan zonder registratie.

## Eerste opdracht

Met `startTask()` zet je een opdracht klaar. Met `task()` controleer je later de status. Start bijvoorbeeld `php artisan tinker` en voer beide voorbeelden in dezelfde sessie uit.

> Een modelopdracht kan AI-tegoed verbruiken.

### Een taak starten

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\TaskRequest;

$client = app(Client::class);
$request = new TaskRequest(
    reference: 'notitie-sdk-01',
    instruction: 'Vat samen in één zin: De vergadering is verplaatst naar donderdag om 10.00 uur.',
    subjectRef: 'notitie-01',
);
$task = $client->startTask($request, 'start-notitie-sdk-01');
$taskId = $task->id;
```

### Het antwoord ophalen

Een taak loopt op de achtergrond. Bewaar het taak-ID. Bij `queued` of `running` voer je na enkele seconden alleen het volgende blok opnieuw uit.

```php
$task = $client->task($taskId);

if ($task->status === 'completed' && $task->resultId !== null) {
    $result = $client->result($task->resultId);
    dump($result->output, $result->openPoints);
} else {
    dump($task->status, $task->actions);
}
```

Een mogelijk antwoord is “De vergadering begint donderdag om 10.00 uur.” Het staat in `$result->output['message']`. Bekijk ook `openPoints` voordat je het antwoord overneemt.

### Dezelfde aanvraag veilig herhalen

Bewaar de referentie, de idempotentiesleutel en de invoer vóór verzending. Bij een verbroken verbinding kan de server de opdracht al hebben ontvangen. Zoek dan eerst op je referentie.

```php
$tasks = $client->get('tasks', ['reference' => 'notitie-sdk-01']);
```

Voor een herhaling gebruik je exact dezelfde invoer en sleutel. Kies voor een nieuwe opdracht een nieuwe `reference` en sleutel. Met `subjectRef` houd je bij waar de opdracht over gaat. Alleen een expliciete `conversationId` koppelt de opdracht aan een eerder gesprek.

## Handleiding

Je kunt direct naar de [methoden](#methoden) of het [testvoorbeeld](#testen) gaan. Het hoofdstuk over Eloquent beschrijft de volgende SDK-versie en is nog niet beschikbaar in 1.0.0.

| Ik wil… | Lees verder |
| --- | --- |
| De verbinding instellen en controleren | [Quickstart](docs/quickstart.md) · [Configuratie](docs/configuratie.md) |
| De client injecteren of de façade gebruiken | [Client en façade](docs/client.md) |
| Een taak starten, volgen, hervatten of annuleren | [Opdrachten en resultaten](docs/opdrachten.md) |
| Een vervolgvraag stellen of een profiel instellen | [Gesprekken en agents](docs/gesprekken.md) |
| Een antwoord met vaste velden ontvangen | [Gestructureerde uitvoer](docs/uitvoer.md) |
| Een chatpagina of zijpaneel toevoegen met Laravel Auth en afzonderlijke saldorechten | [Chat in je applicatie](docs/chat.md) |
| Een tussenvraag tonen en de opdracht bijsturen | [Interactieve taken](docs/interactie.md) |
| Voortgang verwerken met Laravel-events | [Events en achtergrondtaken](docs/events.md) |
| Een medewerker laten beslissen en toegang intrekken | [Goedkeuringen en rechten](docs/goedkeuringen.md) |
| Een document meesturen of een bestand downloaden | [Documenten en bestanden](docs/documenten.md) |
| Een eigen leestool door een worker laten uitvoeren | [Tools en workers](docs/tools.md) · [Voorbeeldtool](examples/FixtureLookup.php) |
| Projecten zoeken en bewerken met Laravel Policies en persoonlijke goedkeuring | [Eloquent-modellen en acties](docs/modellen.md) |
| Tijdelijke fouten opvangen en testantwoorden gebruiken | [Foutafhandeling](docs/fouten.md) · [Testen](docs/testen.md) |

## Methoden

De [client](src/Client.php) is beschikbaar via dependency injection en de [HofmaticAI-façade](src/Facades/HofmaticAI.php). De façade gebruikt dezelfde Laravel-configuratie.

| Handeling | Methoden en resultaat |
| --- | --- |
| Taak beheren | `startTask()`, `task()`, `cancelTask()` en `resumeTask()` geven een [Task](src/Data/Task.php). |
| Opdracht bijsturen | `progress()` geeft de revisie en open vraag. `steerTask()` geeft de bijgewerkte taak. |
| Antwoord en tegoed | `result()` geeft een [TaskResult](src/Data/TaskResult.php). `balance()` geeft een [Balance](src/Data/Balance.php) en vereist `ai-balance:read`. |
| Goedkeuring | `approvals()` geeft een lijst. `approval()`, `decide()` en `acknowledgeDecision()` geven een [ApprovalRequest](src/Data/ApprovalRequest.php). |
| Blijvende toestemming | `permissions()` en `configurePermission()` lezen en wijzigen persoonlijke instellingen. |
| Bronnen en tools | `registerDocument()`, `uploadDocument()` en `registerToolset()` geven de gegevens uit de API terug. |
| Bestanden | `artifacts()` en `artifact()` geven metadata. `downloadArtifact()` geeft een PSR-stream die je zelf sluit. |
| Andere API-paden | `get()`, `getPersonal()`, `post()`, `patch()` en `delete()` geven `data` terug. `getPage()` geeft ook `meta`. Gebruik `Client::segment()` voor één dynamisch padsegment. |

### Gebeurtenissen en lokale tools

[EventFeed](src/Events/EventFeed.php) leest gebeurtenissen met `poll()`. Met `dispatch()` geef je ze door aan Laravel. Bewaar per koppeling en taak het laatst verwerkte volgnummer. Gebruik `recover()` na een onderbreking.

Voor eigen tools implementeer je [LocalTool](src/Tools/LocalTool.php) en registreer je de instantie bij [ToolRegistry](src/Tools/ToolRegistry.php). Na de [registratie](docs/configuratie.md#de-worker-en-persoonlijke-besluiten-registreren) verwerkt één aanroep een begrensd aantal vrijgegeven opdrachten.

```shell
php artisan hofmatic:work --limit=10
```

### Persoonlijke beslissingen

Voor beschermde bronnen controleert je applicatie wie er is ingelogd, welke versie is geselecteerd en wat deze medewerker mag doen. Een vertrouwde uitgever levert het [DecisionProof](src/Data/DecisionProof.php). Broninzage, verwerking en het toepassen van een wijziging zijn afzonderlijke beslissingen. Bewaar het ontvangstbewijs na `decide()` en bevestig het met een nieuw bewijs via `acknowledgeDecision()`.

## Testen

Een voorbeeld voor een Laravel-test met een vaste, fictieve installatie. Dit voorbeeld gebruikt geen AI-tegoed.

```php
use Hofmatic\AI\Client;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();
Http::fake([
    'https://voorbeeld.hofmaticapp.com/api/v1/context' => Http::response([
        'data' => ['environment' => 'test', 'abilities' => ['tasks:read']],
    ]),
]);

$client = new Client(app(\Illuminate\Http\Client\Factory::class),
    'https://voorbeeld.hofmaticapp.com', 'test-key');

$this->assertSame('test', $client->get('context')['environment']);
Http::assertSentCount(1);
```

Wil je aan de SDK zelf werken? Voer de [pakkettests](tests) uit vanuit de hoofdmap van de gekloonde repository. De tests gebruiken fictieve antwoorden en werken zonder API-sleutel.

```shell
composer install
vendor/bin/phpunit
```

## Licentie

De code en documentatie van de HofmaticAI Laravel SDK vallen onder de [MIT-licentie](LICENSE). Je mag de SDK ook in commerciële applicaties gebruiken. Behoud bij verspreiding de auteursrechtvermelding en de licentietekst.

Voor toegang tot de HofmaticAI API heb je een actief abonnement en een API-sleutel nodig. Modelopdrachten kunnen AI-tegoed verbruiken. Voor de dienst gelden de voorwaarden van je abonnement.

De naam Hofmatic en de logo’s in `docs/assets/` vallen buiten de MIT-licentie.

---

[Hofmatic Docs](https://docs.hofmatic.com/hofmatic-ai/laravel-sdk) · [Configuratiebestand](config/hofmatic-ai.php) · [REST-voorbeeld](examples/rest-context.md) · [Pakketdefinitie](composer.json)
