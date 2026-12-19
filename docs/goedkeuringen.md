# Goedkeuringen en rechten

[HofmaticAI Laravel SDK](../README.md#handleiding)

Laat een medewerker een bron beoordelen, bevestig het besluit en beheer blijvende toestemming.

## Een persoonlijk bewijs gebruiken

De koppeling identificeert de applicatie. Een vertrouwde uitgever op je server controleert de ingelogde medewerker, de organisatie en de actuele rechten. De SDK verpakt de ondertekende gegevens als `DecisionProof`. Je applicatie regelt de uitgifte. Laat de browser alleen de keuze doorgeven.

```php
use Hofmatic\AI\Data\DecisionProof;

// Beide waarden komen van de gekoppelde, vertrouwde uitgever.
$readProof = new DecisionProof($encodedPayload, $encodedSignature);
```

> Het bewijs bevat purpose, target, issuer, instance_id, environment, connection_id, organization_ref, reviewer_ref en expires_at. De geldigheidsduur is maximaal vijf minuten. Gebruik base64 voor de payload en de bijbehorende handtekening.

## Open vragen ophalen

Gebruik `approval-requests:read`. Voor `approvals()` met task_id hoort het bewijs bij read_approvals en dat taak-ID. Voor één vraag via `approval()` is het doel het aanvraag-ID. Toon bron, versie, bewerking, vervaltijd en uitsluitend de beschikbare keuzes.

```php
$client = app(\Hofmatic\AI\Client::class);
$questions = $client->approvals($readProof, ['task_id' => $taskId]);
foreach ($questions as $question) {
    dump($question->sourceLabel, $question->operation, $question->choices);
}
```

> De mogelijke keuzes zijn allow_once, deny en, waar aangeboden, allow_always. Selecteer nooit vooraf een toestemming.

## Een besluit vastleggen

Lees vóór een besluit de actuele `ApprovalRequest`. Laat na de keuze een bewijs voor decide_approval maken met het aanvraag-ID, choice, version, binding en request_key. Voor `decide()` heb je approval-requests:decide nodig. Bewaar de geretourneerde receipt bij het lokale besluit.

```php
$current = $client->approval($approvalId, $questionReadProof);
// De uitgever controleert de getoonde versie en de persoonlijke keuze.
$pending = $client->decide($current->id, $decisionProof, $decisionKey);
$receipt = $pending->receipt;
```

> Het bewijs en de meegestuurde idempotentiesleutel gebruiken dezelfde request_key. Bij een gewijzigde aanvraag toon je de nieuwe versie opnieuw.

## De ontvangst bevestigen

Bij awaiting_confirmation wacht HofmaticAI op een bevestiging. Controleer de rechten opnieuw. Onderteken acknowledge_approval voor dezelfde aanvraag met de bijgewerkte versie, binding, oorspronkelijke keuze, receipt en een eigen request_key. Gebruik approval-requests:acknowledge. Bevestig ook een weigering.

```php
$confirmed = $client->acknowledgeDecision(
    $pending->id,
    $acknowledgementProof,
    $acknowledgementKey,
);
```

## Blijvende toestemming intrekken

`permissions()` gebruikt agent-permissions:read en een bewijs voor read_permissions met een leeg doel. `configurePermission()` gebruikt agent-permissions:configure en configure_permission op het specifieke recht. Bind de keuze aan de actuele version en binding. Kies ask voor opnieuw vragen, revoke voor intrekken of block voor blokkeren.

```php
$permissions = $client->permissions($listProof);

// Na de expliciete keuze voor het geselecteerde recht.
$changed = $client->configurePermission(
    $permissionId,
    $changeProof,
    $changeKey,
);
```

> Blijvend toestaan kan alleen via een aanvraag die allow_always aanbiedt. De toestemming blijft gebonden aan de bevoegde medewerker en de betreffende handeling.

## Houd broninzage en verwerking apart

De vertrouwde uitgever kan na expliciete toestemming voor verwerking een kort geldig bewijs voor process_sources meegeven in result.processing_proof. Bind target aan de taak, neem source_ref en source_version uit de selectie over en onderteken de exacte lijst documents. Geef de velden payload en signature door. Ontbreekt dit bewijs, handel dan de afzonderlijke vraag process_document af voordat je het resultaat verwacht.

[Volgende hoofdstuk · Documenten en bestanden →](documenten.md)
