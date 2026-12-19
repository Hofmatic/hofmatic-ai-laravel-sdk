# Documenten en bestanden

[HofmaticAI Laravel SDK](../README.md#handleiding)

Registreer een bronversie, upload de inhoud en download bestanden uit een resultaat.

## Brongegevens registreren

Gebruik een bestaand gesprek en een geautoriseerd bestand van maximaal 5 MiB. De API ondersteunt PDF, TXT, CSV en XLSX. Voor registratie en upload heb je documents:write nodig. Gebruik voor beide dezelfde onveranderlijke bestandsversie.

```php
use Hofmatic\AI\Client;
use Hofmatic\AI\Data\DocumentRequest;

$client = app(Client::class);
$path = storage_path('app/private/planning.pdf');
$document = $client->registerDocument(new DocumentRequest(
    name: 'planning.pdf',
    bytes: filesize($path),
    sha256: hash_file('sha256', $path),
    mediaType: 'application/pdf',
    sourceRef: 'planning-01',
    sourceVersion: 'v1',
    conversationId: $conversationId,
), 'registreer-planning-01-v1');
```

> Voor een bijlage geef je role appendix en als parentId het ID van het hoofddocument uit hetzelfde gesprek mee.

## De inhoud uploaden

Open de goedgekeurde versie na toestemming op de eerste byte. `uploadDocument()` verstuurt de stream één keer. Sluit hem zelf. Lees bij een onderbreking de huidige status voordat je een nieuwe stream opent en dezelfde sleutel opnieuw gebruikt.

```php
$stream = fopen($path, 'rb');
if ($stream === false) {
    throw new RuntimeException('Bestand niet leesbaar.');
}

try {
    $client->uploadDocument($document['id'], $stream, 'upload-planning-01-v1');
} finally {
    fclose($stream);
}

$status = $client->get('documents/'.$document['id'])['status'];
```

> Controleer met documents:read of de status usable is. Bij incomplete ontbreekt een deel van de bron. Stel dan vast wat je nog wel kunt onderbouwen.

## Een versie aan een taak koppelen

Met `DocumentReference` verwijs je naar het document-ID en de geregistreerde bronversie. Gebruik hetzelfde gesprek en onderwerp als bij de registratie. Vul de verwijzingen in vanuit je eigen autorisatiecontrole. Een beschermde taak kan om aparte toestemming voor verwerking vragen.

```php
use Hofmatic\AI\Data\DocumentReference;
use Hofmatic\AI\Data\TaskRequest;

$request = new TaskRequest(
    reference: 'lees-planning-01',
    instruction: 'Zoek de opleverdatum en vermeld de bron.',
    subjectRef: $subjectRef,
    conversationId: $conversationId,
    documentIds: [new DocumentReference($document['id'], 'v1')],
    context: [
        'organization_ref' => $organizationRef,
        'reviewer_ref' => $reviewerRef,
        'module_ref' => $moduleRef,
        'source_ref' => 'planning-01',
        'source_version' => 'v1',
    ],
);
```

> Stuur de opdracht met startTask() zodra de bron bruikbaar is. Combineer documentIds niet met open_document of interactive.

## Een resultaatbestand downloaden

`artifacts()` leest de bestanden van een taak met artifacts:read. `artifact()` haalt de metadata op. `downloadArtifact()` levert een PSR-stream. Voor beschermde resultaten hoort het read_result-bewijs bij het resultaat-ID. Voor een vrij toegankelijk resultaat mag het bewijs null zijn.

```php
$files = $client->artifacts($taskId, $readProof);
if ($files !== []) {
    $id = $files[0]['id'];
    $metadata = $client->artifact($id, $readProof);
    $stream = $client->downloadArtifact($id, $readProof);
    try {
        $digest = hash_init('sha256');
        while (! $stream->eof()) {
            hash_update($digest, $stream->read(8192));
        }
        $sha256 = hash_final($digest);
    } finally {
        $stream->close();
    }
}
```

> Dit voorbeeld berekent alleen de hash. Controleer bij opslag ook de lengte en de hash tegen de geautoriseerde metadata voordat je het bestand beschikbaar maakt.

## Een bron intrekken

Gebruik `delete()` met documents:write voor het bewust intrekken van een bron. Controleer welke resultaten of lopende opdrachten ervan afhankelijk zijn. Kies voor deze handeling een eigen sleutel.

```php
$path = 'documents/'.\Hofmatic\AI\Client::segment($document['id']);
$client->delete($path, $withdrawKey);
```

[Volgende hoofdstuk · Tools en workers →](tools.md)
