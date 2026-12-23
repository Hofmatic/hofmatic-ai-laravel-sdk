# Interactieve taken

[HofmaticAI Laravel SDK](../README.md#handleiding)

Toon een vraag uit een lopende taak, stuur een antwoord terug en hervat dezelfde opdracht.

## Status, voortgang en open besluiten

Gebruik voor een interactieve taak de gewone client met twee afzonderlijke persoonsbewijzen voor dezelfde taak en beoordelaar. Het eerste hoort bij `read_progress`, het tweede bij `read_approvals`.

```php
$snapshot = $client->snapshot($taskId, $progressProof, $approvalsProof);
if ($snapshot->task->status === 'waiting_for_tool') {
    $worker->runReady($snapshot);
}
```

De worker gebruikt zijn eigen sleutel. Een verouderde stap levert geen nieuwe opdracht op. Lees na een actie de actuele status opnieuw. Gebruik voor parallelle leesgroepen de bestaande groepsafhandeling. Zonder vooraf bekende taak blijft `runOnce()` beschikbaar.

Bij een ouder endpoint zonder gecombineerd antwoord zijn `progress` en `approvals` beide null. Haal ze dan afzonderlijk op. Een ongeldige combinatie of geweigerde toegang geeft een fout. Een lege lijst betekent dat er geen open besluiten zijn. Een besluit en de bevestiging van ontvangst blijven afzonderlijke ondertekende handelingen.

## Direct verder na een besluit

Geef bij `acknowledgeDecision($id, $proof, $key, $progressProof)` als vierde argument een apart `read_progress`-bewijs voor de taak mee. De bevestiging kan dan in `ready` de zojuist vrijgegeven taakstap teruggeven. Controleer de taak, referenties, stap en beslissing tegen de eigen opdracht en sla de lokale toestemming op. Roep buiten het opdrachtslot `$worker->dispatchReady($receipt->ready)` aan als die stap aanwezig is. Dit wacht op de lokale commit. In een webrequest start het werk bij het afsluiten van het verzoek, in een achtergrondproces direct.

Laat de periodieke synchronisatie via `$worker->whenIdle($taskId, $synchronize)` lopen zodat ze een actieve aflevering niet dubbel opvraagt. De lokale uitsluiting is alleen een optimalisatie. Een gemist signaal wordt via de gewone synchronisatie opgepakt. De server controleert de actuele claim en rechten bij elke aflevering. Houd het annuleren en bijsturen buiten deze uitsluiting.

## Een interactieve opdracht starten

Zet `interactive` op true. Bepaal de organisatie en de bevoegde medewerker op je server. Voor voortgang, bijsturing en resultaat is een gekoppelde uitgever van persoonlijke bewijzen nodig. Deze route ondersteunt eigen leestools. Gebruik voor `documentIds` of `open_document` een gewone taak.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\TaskRequest;

$client = app(Client::class);
$task = $client->startTask(new TaskRequest(
    reference: 'overleg-plan-01',
    subjectRef: 'overleg-01',
    instruction: 'Maak een agenda. Vraag eerst hoeveel tijd we hebben.',
    context: [
        'interactive' => true,
        'organization_ref' => $organizationRef,
        'reviewer_ref' => $reviewerRef,
    ],
    maxSteps: 8,
), 'start-overleg-plan-01');
```

## Een tussenvraag ophalen

Vraag met `task-progress:read` en een `DecisionProof` voor read_progress op het taak-ID de actuele toestand op. Een tussenvraag staat in prompt. Controleer can_steer voordat je invoer accepteert.

```php
$progress = $client->progress($task->id, $readProof);
if ($progress['can_steer'] && $progress['prompt'] !== null) {
    $question = $progress['prompt'];
}
```

## Meerdere leesvragen tegelijk tonen

Zet in de context van een interactieve TaskRequest ook `independent_reads` op true. Toon de vragen bij iedere voortgangsupdate, ook tijdens het werken. Koppel elk id aan het persoonlijke verzoek uit approvals() en laat de gebruiker per bron beslissen. Een toegestane lezing kan al beginnen terwijl een andere nog wacht.

```php
$progress = $client->progress($task->id, $readProof);
$group = $progress['read_group'] ?? null;
$reviews = collect($progress['reviews'] ?? [])->keyBy('id');
```

Laat de worker beschikbare lezingen verwerken. Beperk iedere eenmalige toestemming tot deze taak, groep, aanvraag en invoer. Gebruik voor afzonderlijke aanvragen buiten een groep de bestaande tool in de voortgang.

## Bezochte websites in je chat tonen

Voeg op een ingerichte koppeling de tools `zoek_openbaar` en `lees_openbaar` toe. Geef in de taakcontext ook `module_ref`, `source_ref` en `source_version` mee. Met `public_web` op `application` verzorgt HofmaticAI het ophalen. Zet `public_read_policy` op `automatic` voor veilige openbare lezingen of kies `ask` voor een persoonlijk verzoek per reeks.

```php
$progress = $client->progress($task->id, $readProof);
$activity = $progress['web_activity'] ?? [];
$reading = $activity['active'] ?? false;
$visits = collect($activity['visits'] ?? [])->unique('url');
$sites = $visits->groupBy(fn (array $visit) =>
    preg_replace('/^www\./i', '', parse_url($visit['url'], PHP_URL_HOST))
);
$pdfs = $visits->where('kind', 'pdf')->count();
```

Ververs bij voortgang en na afronding met een geldig persoonlijk bewijs. Toon de brontitel als gewone tekst en open de oorspronkelijke URL. Gebruik het meegeleverde PNG-pictogram als het beschikbaar is. Laat anders bijvoorbeeld de eerste letter van de hostnaam zien.

## Een antwoord ondertekenen

Laat je eigen vertrouwde server een bewijs voor `steer_task` uitgeven. Gebruik het taak-ID als target, steer als choice, revision als version en de ontvangen binding. Neem de exacte tekst op in message, met maximaal 3.000 tekens. Het volledige bewijs vóór base64-codering mag maximaal 4.096 bytes bevatten. Bewaar de aanvraag met de bijbehorende request_key. Voor bijsturing is tasks:write nodig.

```php
// $steerProof komt van de uitgever in je eigen applicatie.
$task = $client->steerTask($task->id, $steerProof, $requestKey);
```

> Een antwoord op een vraag geldt uitsluitend als bijsturing. Behandel een goedkeuringsverzoek apart. Lees bij een conflict eerst de nieuwe voortgang.

## Een lokaal resultaat bevestigen

Zet `require_receipt` in de context aan als de taak pas klaar is na een lokale wijziging. Lees na de bevoegde opslag de werkelijke uitkomst terug. Neem een compact ontvangstbewijs op als receipt in de ondertekende bijsturing, met maximaal 1.024 bytes JSON. Voor een verplichte broncontrole bevat `required_observations` de namen van geselecteerde, geregistreerde leestools die een geslaagd resultaat moeten opleveren.

## Hervatten, annuleren en afronden

Gebruik voor cancel_task of resume_task de actuele revision, binding en de keuze cancel of resume. Stuur het persoonlijke bewijs als derde argument aan `cancelTask()` of `resumeTask()`. Beantwoord bij waiting_for_input de tussenvraag met `steerTask()`. Vraag bij afronding een nieuw bewijs voor read_result aan met het resultaat-ID als doel.

```php
if ($task->status === 'completed' && $task->resultId !== null) {
    $result = $client->result($task->resultId, $resultProof);
}
```

[Volgende hoofdstuk · Events en achtergrondtaken →](events.md)
