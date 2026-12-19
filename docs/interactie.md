# Interactieve taken

[HofmaticAI Laravel SDK](../README.md#handleiding)

Toon een vraag uit een lopende taak, stuur een antwoord terug en hervat dezelfde opdracht.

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

## Een antwoord ondertekenen

Laat je eigen vertrouwde server een bewijs voor `steer_task` uitgeven. Gebruik het taak-ID als target, steer als choice, revision als version en de ontvangen binding. Neem de exacte tekst op in message, met maximaal 1.600 tekens. Bewaar de aanvraag met de bijbehorende request_key. Voor bijsturing is tasks:write nodig.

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
