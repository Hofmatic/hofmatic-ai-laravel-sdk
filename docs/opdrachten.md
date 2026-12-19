# Opdrachten en resultaten

[HofmaticAI Laravel SDK](../README.md#handleiding)

Gebruik TaskRequest, lees de taakstatus en haal het resultaat en de open punten op.

## Een TaskRequest samenstellen

`reference` identificeert de opdracht binnen je koppeling. `subjectRef` verwijst naar het onderwerp in je eigen applicatie. Beide mogen maximaal 120 tekens bevatten. Gebruik `instruction` voor de vraag, met maximaal 16.000 tekens.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\TaskRequest;

$client = app(Client::class);
$request = new TaskRequest(
    reference: 'agenda-01',
    instruction: 'Maak een agenda met drie punten voor een teamoverleg.',
    subjectRef: 'teamoverleg-01',
    maxSteps: 3,
);
```

## Een taak starten

`startTask()` gebruikt `tasks:write` en retourneert een `Task`. Bewaar vóór het verzoek de invoer, referentie en sleutel. Koppel daarna het taak-ID aan je eigen record. Modelstappen kunnen AI-tegoed gebruiken.

```php
$task = $client->startTask($request, 'start-agenda-01');
$taskId = $task->id;
```

> Een gewone taak accepteert 1 tot 12 stappen en start standaard met een maximum van 6. Een interactieve taak accepteert 2 tot 32 met standaard 24.

## De status lezen

Vraag met `task()` en `tasks:read` de status op in een latere job of request. `isTerminal()` is waar bij completed, failed en cancelled. Alleen bij completed kun je een antwoord verwachten.

```php
$task = $client->task($taskId);
dump($task->status, $task->step, $task->expiresAt, $task->actions);
```

> Bij queued of running wacht je op de volgende status. Bij waiting_for_review, waiting_for_input of waiting_for_tool heeft de taak een besluit, antwoord of toolresultaat nodig.

## Het resultaat gebruiken

`result()` vereist `results:read` en het resultaat-ID. `TaskResult` bevat output, openPoints, evidence en artifacts. Voor beschermde taken geef je als tweede argument een actueel leesbewijs mee.

```php
if ($task->status === 'completed' && $task->resultId !== null) {
    $result = $client->result($task->resultId);
    $answer = $result->output['message'] ?? null;
    $unresolved = $result->openPoints;
}
```

## Annuleren of hervatten

Laat alleen acties uit `$task->actions` zien waarvoor de gebruiker bevoegd is. Geef na een bewuste keuze een eigen sleutel mee. Voor `cancelTask()` is tasks:cancel nodig en voor `resumeTask()` tasks:resume. Een interactieve taak vereist ook een ondertekend besluit als derde argument.

```php
if ($choice === 'cancel' && in_array('cancel', $task->actions, true)) {
    $task = $client->cancelTask($task->id, $cancelKey);
} elseif ($choice === 'resume' && in_array('resume', $task->actions, true)) {
    $task = $client->resumeTask($task->id, $resumeKey);
}
```

> Bij paused_budget kun je na aanvulling van het gedeelde tegoed dezelfde taak hervatten. Bij reconciling controleer je eerst de eerdere uitvoering.

## Het tegoed opvragen

Gebruik een sleutel met ai-balance:read. De SDK geeft een Balance terug. Het tijdstip van vernieuwing kan ontbreken.

```php
$balance = $client->balance();
dump(
    $balance->weekRemainingPercent,
    $balance->extraTokens,
    $balance->renewsAt?->format(DATE_ATOM),
);
```

[Volgende hoofdstuk · Gesprekken en agents →](gesprekken.md)
