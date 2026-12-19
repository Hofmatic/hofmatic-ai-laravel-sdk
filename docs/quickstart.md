# Quickstart HofmaticAI Laravel SDK

[HofmaticAI Laravel SDK](../README.md#handleiding)

Met de HofmaticAI Laravel SDK start je vanuit je applicatie een AI-opdracht, volg je de voortgang en haal je het resultaat op.

## Wat je nodig hebt

Je hebt Laravel 13, PHP ^8.4 en Composer nodig. Gebruik het installatieadres en een API-sleutel met tasks:write, tasks:read en results:read uit het Hofmatic klantenpaneel.

## Installeren via GitHub

Voer deze opdrachten uit in de hoofdmap van je Laravel-project. Composer voegt de GitHub-repository toe aan `composer.json` en kiest de nieuwste stabiele versie van `hofmatic/ai-laravel` die bij je project past.

```shell
composer config repositories.hofmatic-ai vcs https://github.com/Hofmatic/hofmatic-ai-laravel-sdk.git
composer require hofmatic/ai-laravel
```

> Laravel registreert de serviceprovider automatisch. Controleer de geïnstalleerde versie met composer show hofmatic/ai-laravel. Neem composer.lock op in je versiebeheer zodat je in elke omgeving dezelfde versie gebruikt.

## Je installatie configureren

Zet beide waarden in de serveromgeving of in je lokale .env. Vervang de voorbeeldwaarden. De SDK voegt /api/v1 en de Authorization-header toe.

```dotenv
HOFMATIC_AI_URL=https://voorbeeld.hofmaticapp.com
HOFMATIC_AI_KEY=vervang-door-je-sleutel
```

## De verbinding testen

Controleer de omgeving en de rechten in de uitvoer. Deze controle gebruikt geen AI-tegoed.

```shell
php artisan config:clear
php artisan hofmatic:check
```

> De volgende stap start één modelopdracht en kan AI-tegoed verbruiken.

## Een opdracht starten

Voer dit PHP-voorbeeld uit in je Laravel-applicatie, bijvoorbeeld in een sessie met php artisan tinker. Gebruik voor elke nieuwe opdracht een eigen referentie en idempotentiesleutel. Bewaar het teruggegeven taak-ID.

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

## Het antwoord ophalen

Gebruik in dezelfde sessie het taak-ID. Krijg je queued of running terug? Voer dan na enkele seconden alleen dit blok opnieuw uit. Bij completed bevat output het antwoord en vind je eventuele open vragen in openPoints.

```php
$task = $client->task($taskId);

if ($task->status === 'completed' && $task->resultId !== null) {
    $result = $client->result($task->resultId);
    dump($result->output, $result->openPoints);
} else {
    dump($task->status, $task->actions);
}
```

> In de samenvatting horen donderdag en 10.00 uur terug te komen. Voor deze losse opdracht heb je geen eigen tool of worker nodig.

[Volgende hoofdstuk · Configuratie →](configuratie.md)
