# Foutafhandeling

[HofmaticAI Laravel SDK](../README.md#handleiding)

Herken onzekere uitkomsten, respecteer Retry-After en herhaal een opdracht met dezelfde sleutel.

## Een API-fout uitlezen

`ApiException` bevat status, errorCode, retryAfterSeconds en attemptsMade. Met `isTemporary()` herken je de tijdelijke HTTP-statussen 408, 429, 502, 503 en 504. Log alleen de noodzakelijke foutgegevens.

```php
use Hofmatic\AI\Exceptions\ApiException;

try {
    $task = $client->task($taskId);
} catch (ApiException $error) {
    logger()->warning('HofmaticAI kon de taak niet ophalen.', [
        'status' => $error->status,
        'code' => $error->errorCode,
        'attempts' => $error->attemptsMade,
    ]);
    throw $error;
}
```

## Een aanvraag veilig herhalen

Gebruik voor iedere wijziging een unieke idempotentiesleutel van 8 tot 255 zichtbare ASCII-tekens zonder spaties. De client probeert tijdelijke fouten en verbindingsproblemen binnen de ingestelde grenzen opnieuw. Als Retry-After langer is dan `maximum_retry_delay_ms` toestaat, krijg je de fout terug. Plan een volgende poging dan pas na de aangegeven wachttijd.

> Een documentstream wordt niet automatisch opnieuw verstuurd. Controleer eerst de status en open voor een nieuwe poging dezelfde bytes vanaf het begin.

## Een onbekende uitkomst herstellen

Bij `TransportException` kan je opdracht al zijn ontvangen. Zoek met de opgeslagen referentie. Vind je een taak, volg dan die taak. Als je toch opnieuw moet verzenden, hergebruik je de exacte invoer en sleutel. Ook een fout na een eerdere onzekere poging bewijst niet dat de eerste aanvraag is mislukt.

```php
$matches = $client->get('tasks', ['reference' => $request->reference]);
if ($matches !== []) {
    $task = $client->task($matches[0]['id']);
}
```

## Fouten die je eerst moet oplossen

1. Controleer bij 401 het basisadres en de sleutel. Controleer bij 403 de rechten en het persoonlijke bewijs.
2. Lees bij 409 de actuele versie en vergelijk de eerdere invoer. Controleer bij 422 de aanvraag en het schema.
3. Bij ProtocolException wijkt de respons af van het verwachte formaat. Controleer de versie en het contract.
4. Bij InvalidArgumentException controleer je de lokale configuratie en invoer voordat je opnieuw probeert.

[Volgende hoofdstuk · Testen met Laravel →](testen.md)
