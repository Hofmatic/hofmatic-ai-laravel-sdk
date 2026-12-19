# Events en achtergrondtaken

[HofmaticAI Laravel SDK](../README.md#handleiding)

Verwerk voortgang met EventFeed, stuur Laravel-events door en voorkom dubbel werk na een onderbreking.

## Gebeurtenissen ophalen

`EventFeed::poll()` haalt één pagina op. Geef het laatst verwerkte volgnummer mee in after. Met een taak-ID gebruik je task-events:read. Zonder taak-ID lees je met events:read de gebeurtenissen van de koppeling. Het standaardmaximum is 50 per pagina. Kies een limiet van 1 tot 100.

```php
use Hofmatic\AI\Events\EventFeed;

$feed = app(EventFeed::class);
$events = $feed->poll(after: 0, taskId: $taskId, limit: 25);

foreach ($events as $event) {
    dump($event->id, $event->type, $event->taskId, $event->data);
}
```

> Dit is polling. Plan zelf de volgende ronde. Lees het antwoord via result() zodra de taak klaar is.

## Doorgeven aan Laravel

Registreer een listener voor `Hofmatic\AI\Events\Event`. De onderstaande code past in de boot-methode van een serviceprovider. Verwerk alleen gebeurtenissen voor de juiste koppeling en bevoegde gebruiker.

```php
\Illuminate\Support\Facades\Event::listen(
    \Hofmatic\AI\Events\Event::class,
    function (\Hofmatic\AI\Events\Event $event): void {
        // Werk je lokale taakoverzicht bij op basis van het unieke event-ID.
    },
);
```

## Voortgang bewaren

`dispatch()` roept na elk doorgegeven event je checkpoint-functie aan. In dit voorbeeld is `$cursor` je eigen opgeslagen model voor deze koppeling en taak. Maak de verwerking herhaalbaar, ook als het proces stopt tussen doorgeven en bewaren.

```php
$save = function (int $id) use ($cursor): void {
    $cursor->last_event_id = $id;
    $cursor->saveOrFail();
};

$after = $feed->dispatch((int) $cursor->last_event_id, $save, $taskId);
```

> Een listener in een wachtrij kan later draaien. Het checkpoint bevestigt dan dat Laravel de gebeurtenis heeft ontvangen.

## Herstellen na een onderbreking

`recover()` laat eerst je applicatie de toestand opnieuw lezen en hervat daarna vanaf het opgeslagen volgnummer. Vul de functie voor je eigen toepassing aan met de actuele goedkeuringen en het saldo als je die toont.

```php
$after = $feed->recover(
    after: (int) $cursor->last_event_id,
    refreshState: function () use ($client, $taskId, $cursor): void {
        $cursor->task_status = $client->task($taskId)->status;
        $cursor->saveOrFail();
    },
    checkpoint: $save,
    taskId: $taskId,
);
```

## Een Laravel-job plannen

Bewaar het taak-ID na het starten en geef dat ID aan je eigen job mee. Injecteer `Client` of `EventFeed` in handle. Laat een volgende job de status controleren zolang de taak loopt. Stop bij een eindstatus en wacht bij een open beslissing op een bevoegde medewerker. De opdracht `hofmatic:work` is bedoeld voor lokale tools.

[Volgende hoofdstuk · Goedkeuringen en rechten →](goedkeuringen.md)
