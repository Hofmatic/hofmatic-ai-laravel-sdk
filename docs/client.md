# Client en façade

[HofmaticAI Laravel SDK](../README.md#handleiding)

Injecteer de client in een controller of job en gebruik de façade voor korte aanroepen.

## Dependency injection

Laravel levert de geconfigureerde `Client` via de servicecontainer. In dit voorbeeld leest een service het resterende weektegoed met `ai-balance:read`. In de volgende voorbeelden is `$client` steeds deze instantie.

```php
use Hofmatic\AI\Client;

final class Weektegoed
{
    public function __construct(private Client $client) {}

    public function resterendPercentage(): float
    {
        return $this->client->balance()->weekRemainingPercent;
    }
}
```

## De HofmaticAI-façade

De façade verwijst naar dezelfde client. De context bevat onder meer het installatie-ID, de omgeving en de actuele rechten van de koppeling.

```php
use Hofmatic\AI\Facades\HofmaticAI;

$context = HofmaticAI::get('context');
$kanStarten = in_array('tasks:write', $context['abilities'], true);
```

## Relatieve API-paden

Gebruik `get()` voor de inhoud van data. Met `getPage()` krijg je ook meta terug. Voor takenlijsten gebruik je de ID van het laatste item als `after`. Gebruik `Client::segment()` voor één dynamisch padsegment.

```php
use Hofmatic\AI\Client;

$client = app(Client::class);
$page = $client->getPage('tasks', ['limit' => 10]);
foreach ($page['data'] as $row) {
    $id = Client::segment($row['id']);
    $details = $client->get('tasks/'.$id);
}
```

> De client voegt /api/v1 en de Bearer-header toe. Geef een relatief pad mee, zonder domein of querystring.

## Gegevens wijzigen

`post()` en `patch()` ontvangen een relatief pad, een array en een idempotentiesleutel. Voor `delete()` geef je het pad en de sleutel door. Alle drie retourneren een array. Bij een leeg antwoord met HTTP 204 krijg je een lege array terug.

```php
$conversation = $client->post('conversations', [
    'title' => 'Teamoverleg',
    'subject_ref' => 'overleg-01',
], 'gesprek-overleg-01');
```

> Je hebt conversations:write nodig. Gebruik voor iedere nieuwe handeling een eigen sleutel.

## Een persoonlijk bewijs meesturen

Met `getPersonal()` voeg je een `DecisionProof` toe aan een leesverzoek. Gebruik voor beschermde resultaten bij voorkeur `result()`. Het bewijs voor `read_result` hoort bij het resultaat-ID.

```php
$data = $client->getPersonal(
    'results/'.\Hofmatic\AI\Client::segment($resultId),
    $readProof,
);
```

[Volgende hoofdstuk · Opdrachten en resultaten →](opdrachten.md)
