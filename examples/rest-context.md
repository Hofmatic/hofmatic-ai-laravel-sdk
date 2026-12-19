# HofmaticAI aanroepen met curl

Gebruik een POSIX-shell met curl en de omgevingsvariabelen uit de [quickstart](../docs/quickstart.md). Controleer eerst de verbinding. Deze aanvraag toont de omgeving en de rechten van je sleutel en kost geen AI-tegoed.

```sh
: "${HOFMATIC_AI_URL:?Stel het installatieadres in}"
: "${HOFMATIC_AI_KEY:?Stel de API-sleutel in}"
origin=${HOFMATIC_AI_URL%/}
curl --fail-with-body --silent --show-error \
  --proto '=https' \
  -H "Authorization: Bearer $HOFMATIC_AI_KEY" \
  -H 'Accept: application/json' \
  "$origin/api/v1/context"
```

## Een opdracht starten

Heb je de opdracht al gestart in Laravel? Ga dan direct naar [Status en resultaat ophalen](#status-en-resultaat-ophalen) met je bestaande taak-ID. Het volgende blok start een aparte opdracht en kan AI-tegoed verbruiken.

Voer het blok uit in dezelfde shell. Geef elke nieuwe opdracht een eigen referentie en idempotentiesleutel. Herhaal je een aanvraag na een verbindingsfout, gebruik dan dezelfde sleutel en stuur de oorspronkelijke JSON ongewijzigd mee. Zelfs andere spaties kunnen een HTTP 409 veroorzaken.

```sh
curl --fail-with-body --silent --show-error \
  --proto '=https' \
  -H "Authorization: Bearer $HOFMATIC_AI_KEY" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: start-notitie-rest-01' \
  --data-binary '{
    "reference": "notitie-rest-01",
    "subject_ref": "notitie-01",
    "instruction": "Vat samen in één zin: De vergadering is verplaatst naar donderdag om 10.00 uur."
  }' \
  "$origin/api/v1/tasks"
```

Bij HTTP 202 is de opdracht geaccepteerd. Bewaar het taak-ID uit `data.id`.

## Status en resultaat ophalen

Vervang `taak-id` door de waarde van `data.id`. Bij `queued` of `running` kun je de status na enkele seconden opnieuw ophalen.

```sh
curl --fail-with-body --silent --show-error \
  --proto '=https' \
  -H "Authorization: Bearer $HOFMATIC_AI_KEY" \
  -H 'Accept: application/json' \
  "$origin/api/v1/tasks/taak-id"
```

Is `data.status` gelijk aan `completed`? Vervang dan `resultaat-id` door `data.result_id` uit het statusantwoord. De samenvatting staat in `data.output.message`. Controleer ook `data.open_points`.

```sh
curl --fail-with-body --silent --show-error \
  --proto '=https' \
  -H "Authorization: Bearer $HOFMATIC_AI_KEY" \
  -H 'Accept: application/json' \
  "$origin/api/v1/results/resultaat-id"
```
