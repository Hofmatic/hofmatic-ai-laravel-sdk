# Gestructureerde uitvoer

[HofmaticAI Laravel SDK](../README.md#handleiding)

Beschrijf de verwachte velden met outputSchema en controleer de waarden voordat je ze gebruikt.

## Een schema definiëren

Gebruik een object met expliciete `properties`. Zet verplichte velden in `required`. Dit voorbeeld vraagt om een korte samenvatting en een aanduiding of de notitie een tijdstip noemt.

```php
$schema = [
    'type' => 'object',
    'properties' => [
        'message' => ['type' => 'string', 'maxLength' => 240],
        'tijdGenoemd' => ['type' => 'boolean'],
    ],
    'required' => ['message', 'tijdGenoemd'],
    'additionalProperties' => false,
];
```

## Het schema meesturen

Geef het schema mee aan `TaskRequest` als `outputSchema`. De SDK zet dit om naar het API-veld `output_schema`.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\TaskRequest;

$client = app(Client::class);
$task = $client->startTask(new TaskRequest(
    reference: 'samenvatting-01',
    subjectRef: 'overleg-01',
    instruction: 'Vat samen in message en geef tijdGenoemd als boolean. Het overleg is om 10.00 uur.',
    outputSchema: $schema,
), 'start-samenvatting-01');
```

## De uitvoer controleren

Lees de taak later opnieuw. Controleer ook de open punten en de inhoud van het antwoord. Een geldig gegevenstype zegt nog niets over de feitelijke juistheid.

```php
$task = $client->task($task->id);
if ($task->status === 'completed' && $task->resultId !== null) {
    $result = $client->result($task->resultId);
    if ($result->openPoints === []) {
        dump($result->output['message'], $result->output['tijdGenoemd']);
    }
}
```

## Ondersteunde velden

Gebruik object, array, string, number, integer, boolean of null als type. De validator ondersteunt type, description, properties, required, additionalProperties, items, enum, maxLength en maxItems. Onbekende velden zijn standaard uitgesloten. Houd het resultaat een object. De maximale lengte per string is 16.000 tekens en een lijst bevat maximaal 500 elementen.

[Volgende hoofdstuk · Interactieve taken →](interactie.md)
