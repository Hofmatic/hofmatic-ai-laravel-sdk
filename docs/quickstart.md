# Quickstart HofmaticAI Laravel SDK

[HofmaticAI Laravel SDK](../README.md#handleiding)

Met de HofmaticAI Laravel SDK start je vanuit je applicatie een AI-opdracht, volg je de voortgang en haal je het resultaat op.

## Installeren via Composer

Gebruik Laravel 13 en PHP `^8.4`. Voer dit commando uit in de hoofdmap van je Laravel-project. Composer haalt de SDK op via Packagist.

```shell
composer require hofmatic/ai-laravel
```

> Laravel registreert de serviceprovider automatisch. Controleer de geïnstalleerde versie met `composer show hofmatic/ai-laravel` en neem `composer.lock` op in je versiebeheer.

## Je API-sleutel instellen

Open je HofmaticAI-abonnement in het klantenpaneel. Kopieer het API-adres en maak bij **API-sleutels → Toevoegen** een sleutel met het profiel **Basis**. Dit geeft `tasks:write`, `tasks:read` en `results:read`. Wil je ook de [interactieve chat](chat.md) gebruiken? Kies dan **Chat met eigen tools**. Stel het adres en de sleutel in op de server of in je lokale `.env`. De SDK voegt `/api/v1` en de autorisatieheader toe.

```dotenv
HOFMATIC_AI_URL=https://voorbeeld.hofmaticapp.com
HOFMATIC_AI_KEY=vervang-door-je-sleutel
```

> De sleutel is één keer zichtbaar. Bewaar hem buiten je repository en je frontend.

## De verbinding testen

Voer dit commando uit en controleer de omgeving en de drie rechten in de uitvoer. De controle kost geen AI-tegoed. Zie je lokaal nog de oude instellingen? Voer dan `php artisan config:clear` uit en probeer het opnieuw.

```shell
php artisan hofmatic:check
```

Voor eigen tools en persoonlijke besluiten volg je ook de [registratie](configuratie.md#de-worker-en-persoonlijke-besluiten-registreren) met `php artisan migrate` en `php artisan hofmatic-ai:setup`.

> De volgende stap start één modelopdracht en kan AI-tegoed verbruiken.

## Een opdracht starten

Start bijvoorbeeld `php artisan tinker` in je projectmap. Voer het PHP-voorbeeld één keer uit en houd de sessie open. Gebruik voor elke nieuwe opdracht een eigen referentie en idempotentiesleutel.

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

Voer dit blok in dezelfde sessie uit. Bij `queued` of `running` wacht je enkele seconden en herhaal je alleen dit blok. Bij `completed` bevat `output` het antwoord en staan eventuele open vragen in `openPoints`.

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
