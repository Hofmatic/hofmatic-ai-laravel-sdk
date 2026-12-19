# Gesprekken en agents

[HofmaticAI Laravel SDK](../README.md#handleiding)

Hergebruik gesprekscontext of maak een agentprofiel met eigen instructies.

## Een nieuw gesprek beginnen

Zonder `conversationId` start een taak een eigen gesprek. De taak geeft dat ID terug. Wil je het gesprek vooraf aanmaken, bijvoorbeeld om documenten te registreren? Gebruik dan `conversations:write` en bewaar het ID bij de bevoegde gebruiker.

```php
$client = app(\Hofmatic\AI\Client::class);
$conversation = $client->post('conversations', [
    'title' => 'Teamoverleg',
    'subject_ref' => 'overleg-01',
], 'gesprek-overleg-01');
$conversationId = $conversation['id'];
```

## Een vervolgvraag stellen

Gebruik de afgeronde notitietaak uit de quickstart als `$task`. Geef de `conversationId` en dezelfde `subjectRef` mee. Controleer of de gebruiker toegang heeft tot dat gesprek. Laat conversationId weg om een nieuw gesprek te starten. Deze vervolgvraag kan opnieuw AI-tegoed verbruiken.

```php
$followUp = new \Hofmatic\AI\Data\TaskRequest(
    reference: 'notitie-sdk-02',
    instruction: 'Hoe laat begint de vergadering?',
    subjectRef: $task->subjectRef,
    conversationId: $task->conversationId,
);
$next = $client->startTask($followUp, 'start-notitie-sdk-02');
```

## Welke context blijft beschikbaar?

Een vervolgtaak mag alleen geautoriseerde context uit dat gesprek gebruiken. Bewaar gesprek, gebruiker, organisatie en koppeling samen. Controleer bij elke nieuwe vraag de toegang tot de gekozen bronnen. Een gesprek geeft geen blijvende bronrechten en creëert geen persoonlijk geheugen over gesprekken heen.

## Een agentprofiel maken

Met `agents:write` leg je herbruikbare instructies vast. Geef in `tools` de toegelaten namen op. Een lege lijst past bij teksttaken zonder tools.

```php
$agent = $client->post('agents', [
    'name' => 'Redacteur',
    'instructions' => 'Schrijf in eenvoudig Nederlands. Behoud feiten en datums.',
    'tools' => [],
], 'maak-redacteur-01');
```

## Een profiel gebruiken

Gebruik `agentId` bij de opdracht. Hiervoor is naast tasks:write ook agents:read nodig. De taak is gekoppeld aan de versie van het profiel waarmee deze start.

```php
$request = new \Hofmatic\AI\Data\TaskRequest(
    reference: 'redactie-01',
    instruction: 'Herschrijf: De aanvang van de bijeenkomst is om 10.00 uur.',
    subjectRef: 'overleg-01',
    agentId: $agent['id'],
);
$task = $client->startTask($request, 'start-redactie-01');
```

## Een profiel wijzigen

Lees het actuele profiel en stuur de versie mee met `patch()`. Controleer bij een versieconflict de wijzigingen voordat je verdergaat. Een gewijzigde profielversie kan bestaande taken en beschermde resultaten blokkeren.

```php
$path = 'agents/'.\Hofmatic\AI\Client::segment($agent['id']);
$current = $client->get($path);
$updated = $client->patch($path, [
    'version' => $current['version'],
    'instructions' => 'Schrijf bondig. Behoud alle namen en datums.',
], 'wijzig-redacteur-02');
```

[Volgende hoofdstuk · Gestructureerde uitvoer →](uitvoer.md)
