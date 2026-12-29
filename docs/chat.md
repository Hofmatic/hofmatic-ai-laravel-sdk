# Chat in je Laravel-applicatie

[HofmaticAI Laravel SDK](../README.md#handleiding)

Met de chatpagina kunnen ingelogde gebruikers een vraag stellen, eerdere gesprekken zoeken en verder praten. Dezelfde bediening past in een eigen pagina, in een zijpaneel en achter een zwevende knop. De SDK levert de gebouwde JavaScript- en CSS-bestanden mee. De gastapplicatie heeft hiervoor geen Node-installatie nodig.

## Activeren

Volg eerst de [quickstart](quickstart.md) voor de verbinding. Gebruik de gewone API-sleutel met de benodigde taak- en resultaatrechten. Alleen voor saldo is ook leesrecht op het tegoed nodig. De sleutel blijft op de Laravel-server.

```dotenv
HOFMATIC_AI_CHAT=true
HOFMATIC_AI_CHAT_PATH=hofmatic-ai
HOFMATIC_AI_CHAT_NAME=HofmaticAI
```

Voeg in je gebruikersmodel een methode toe. Vervang de voorbeeldrechten door eigen Gates of Policies.

```php
use Hofmatic\AI\Chat\ChatPermissions;

public function hofmaticChat(): ChatPermissions
{
    return ChatPermissions::make()
        ->chat($this->can('use-assistant'))
        ->allow('upload', $this->can('upload-ai-files'))
        ->allow('decide', $this->can('review-ai-requests'))
        ->viewBalance($this->can('view-ai-credit'));
}
```

Bij meerdere organisaties voeg je `->scope($team->getKey())` toe. Gebruik hiervoor de **actuele, toegestane** organisatie uit de servercontext. Controleer het lidmaatschap en de rechten binnen die organisatie. De scope scheidt de lokale gesprekshistorie. De ingestelde API-verbinding bepaalt van welke organisatie je het tegoed ziet. Laat het recht uit als de gebruiker het saldo van die verbinding niet mag zien.

Zonder gebruikersmethode raadpleegt de SDK de Laravel Gates `hofmatic-ai.chat`, `hofmatic-ai.upload`, `hofmatic-ai.decide` en `hofmatic-ai.balance`. Een gebruiker zonder toekenning heeft geen toegang. Met de methode gelden de rechten uit die methode. Het bestaande `hofmaticAI()` voor Eloquent-registratie heeft een ander doel.

De routes gebruiken `web` en `auth`. Kies desgewenst een guard met `HOFMATIC_AI_CHAT_GUARD=admin`. Voeg extra middleware voor bijvoorbeeld de actieve organisatie toe aan `chat_middleware` in `config/hofmatic-ai.php`. Bouw na een configuratiewijziging eventuele configuratie- en routecaches opnieuw op. Open daarna `/hofmatic-ai` of gebruik `route('hofmatic-ai.chat.index')`. Standaard staan de routes uit.

## Plaats in de interface

Kies één van deze Blade-varianten in een pagina met sessie en CSRF-bescherming.

```blade
<x-hofmatic-ai::chat />
<x-hofmatic-ai::sidebar />
<x-hofmatic-ai::chat mode="floating" name="Assistent" />
```

Gebruik desgewenst CSS-variabelen op de component of een ouder. `--hofmatic-chat-accent` bepaalt de accentkleur, `--hofmatic-chat-height` de ingebedde hoogte en `--hofmatic-chat-layer` de laag van het paneel. Gebruik HTTPS of localhost. Laat pagina's met persoonlijke gegevens en CSRF-tokens buiten een gedeelde paginacache.

Op een toetsenbord met muis verstuurt Enter het bericht en begint Shift+Enter een regel. Op een aanraakscherm gebruik je de verzendknop. Sluiten van het paneel bewaart je concept zolang de pagina open blijft. Je kunt een lopende opdracht opnieuw openen. De chat haalt tijdens de opdracht de actuele status op en toont het antwoord zodra het klaar is. Stoppen en hervatten verschijnen als de API deze acties aanbiedt.

## Gegevens en rechten

- `ApiChat` start taken via de API en koppelt vervolgvragen aan dezelfde API-conversatie. De API bepaalt welke eerdere informatie nog beschikbaar is. De SDK haalt het saldo alleen op als de gebruiker erom vraagt en beide rechten heeft.
- De standaarddriver bewaart een versleutelde index en gesprekken in Laravel Cache, per verbinding, guard, gebruiker en scope. `chat_history_days` is standaard 30 dagen vanaf de laatste verwerking van het gesprek. Gebruik een blijvende cache met locks die alle applicatieservers delen. Bij een databaseregistratie blijft de geschiedenis beschikbaar wanneer je de primaire API-sleutel op dezelfde koppeling vervangt en de setup herhaalt. Cacheverlies, een andere registratie of een gewijzigde Laravel-sleutel kan de lokale geschiedenis ontoegankelijk maken. De bewaartermijn van de API staat hier los van.
- De browser stuurt lokale gespreks-ID's en een revisie mee. Laravel controleert de toegang bij elk verzoek. Herhalen van dezelfde verzending met dezelfde aanvraag-ID start geen extra taak. Berichten worden als tekst getoond.

## Automatisch beschikbare tools

De standaarddriver kijkt bij elke nieuwe vraag welke tools en modellen de applicatie via de [SDK](tools.md) heeft geregistreerd. De gebruiker moet toegang tot de chat hebben en een persoonlijk besluit mogen nemen. Met alleen chatrecht blijven tekstgesprekken beschikbaar. De pagina heeft geen aparte lijst van toolnamen nodig.

### De verbinding eenmalig instellen

Stel `HOFMATIC_AI_URL` en `HOFMATIC_AI_KEY` op de server in. Volg de [registratiestappen](configuratie.md#de-worker-en-persoonlijke-besluiten-registreren) met `php artisan migrate` en `php artisan hofmatic-ai:setup`. Na goedkeuring gebruikt de chat de identiteit uit de database en ondertekent Laravel de besluiten op de server.

### Bestaande handmatige configuratie

Zolang je geen databaseregistratie gebruikt, blijven deze instellingen bruikbaar.

| Instelling | Functie |
|---|---|
| `HOFMATIC_AI_URL` en `HOFMATIC_AI_KEY` | API-verbinding voor taken, resultaten, profielen, toolsets, voortgang en besluiten |
| `HOFMATIC_AI_WORKER_KEY` | Afzonderlijke sleutel voor reserveren en afleveren van toolverzoeken |
| `HOFMATIC_AI_INSTANCE`, `HOFMATIC_AI_ENVIRONMENT`, `HOFMATIC_AI_CONNECTION` | Installatie, omgeving en API-verbinding waarop de beoordelaar geregistreerd is |
| `HOFMATIC_AI_ORGANIZATION`, `HOFMATIC_AI_ISSUER` | Organisatie en uitgever van persoonsbewijzen |
| `HOFMATIC_AI_APPROVAL_PRIVATE_KEY` | De bij de geregistreerde publieke sleutel behorende base64-gecodeerde Ed25519-privésleutel, uitsluitend serverzijdig. Vereist PHP Sodium. |

De standaarddriver gebruikt `getAuthIdentifier()` als beoordelaarsreferentie. Gebruik een unieke lokale identiteit binnen de ingestelde organisatie. Controleer of de verbinding bevoegd is voor profielen en toolsets aanmaken en lezen, taken starten en volgen, voortgang en resultaten lezen, bijsturen en persoonlijke besluiten nemen en bevestigen. De worker heeft alleen de eigen toolrechten nodig. Bij een al gepubliceerde configuratie kun je dezelfde velden rechtstreeks in `config/hofmatic-ai.php` koppelen. Houd sleutels buiten de browser, versiecontrole en logs.

### Een bestaande tool beschikbaar maken

```php
use Hofmatic\AI\Tools\ToolRegistry;

$this->app->afterResolving(ToolRegistry::class, function (ToolRegistry $registry) {
    $registry->register(app(\App\AI\SearchProjects::class));
});
```

Met een optionele tweede parameter op `register` bepaalt een toepassing of een omschrijving voor de ingelogde gebruiker en de betreffende ingang zichtbaar mag zijn. Bijvoorbeeld `fn ($user, $channel) => $channel === 'chat' && $user->can('search-projects')`. De laatst geregistreerde versie per naam is beschikbaar voor nieuw werk. Lopende aanvragen behouden hun vastgelegde versie en stoppen bij gewijzigde zichtbaarheid. De geteste API accepteert maximaal 512 tools per profiel, taak en toolset, met een aanvraaggrens van 256 KiB. Oudere API-versies kunnen een kleinere verzameling accepteren.

- `read` komt in de actieve toolset. De gebruiker krijgt de omschrijving en de concrete argumenten te zien. Pas na een persoonlijk leesbesluit kan de worker de vrijgegeven stap reserveren. De chat kan die stap tijdens het verversen afhandelen. Een losse SDK-worker gebruikt dezelfde registraties en gedeelde cache.
- Gebruik `Hofmatic\AI\Chat\ChatBinding::actor($call)` in een lokale tool om de gekoppelde gebruiker op te vragen. Controleer in `authorize` de concrete bevoegdheid, waarden en bron. Controleer deze opnieuw bij uitvoering. Voor andere ingangen blijft hun eigen identiteitskoppeling gelden.
- `write` en `proposal` worden beschreven als voor te leggen handelingen. Een klik op **Goedkeuren en uitvoeren** geeft alleen de getoonde handeling vrij. De server bewaart de argumenten. Gebruik `$call->id` voor een eenmalige, transactionele verwerking met ontvangstbewijs. De tool blijft zelf verantwoordelijk voor invoercontrole en domeinregels.
- [Eloquent-modellen](modellen.md) krijgen hun geregistreerde leesfuncties en toegestane acties via het modelregister. Voor aanmaken, bewerken en eigen modelacties publiceer en draai je één keer de migratie voor `hofmatic-ai-models`. De standaarddriver bewaart het voorstel, toont de verschillen en controleert na akkoord de actuele Policy, scope en recordversie. Het getoonde modelvoorstel wordt als geheel goedgekeurd of afgewezen. Bij een verouderd voorstel moet je een nieuw voorstel vragen.

De chat ondersteunt bijsturen, vragen om aanvullende informatie, stoppen en hervatten als de taak dit aanbiedt. De ondertekende versie en het actuele besluit komen van de server. Een nieuw bericht tijdens een lopende taak kan alleen bijlagen toevoegen als de taak met de bijlagetool gestart is.

### Bestanden

Geef voor bijlagen zowel `upload` als `decide`. De chat behandelt een bijlage als een lokale leesbron met een eigen referentie. De SDK bewaart de inhoud versleuteld in Laravel Cache met een geldigheid van 24 uur. Dit vereist een cachestore die de bestandsgrootte ondersteunt. De bewaartermijn van reeds gedeelde tekst in gesprekken en resultaten staat hier los van. De browser accepteert per bericht maximaal tien bestanden van 10 MiB per bestand, binnen de PHP-uploadlimieten.

De lezer ondersteunt UTF-8-tekst in TXT, Markdown, CSV, TSV en JSON. Voor PDF-tekst is `pdftotext` nodig, configureerbaar met `HOFMATIC_AI_PDFTOTEXT`. Voor XLSX installeer je `phpoffice/phpspreadsheet` en de zip-extensie. De lezer levert maximaal 50 rijen per pagina, wisselt tussen werkbladen en laat formules als tekst staan. Een leesverzoek geldt voor één pagina. Het werkboek mag uitgepakt maximaal 64 MiB omvatten. Behandel een werkboek als één bestand, ook wanneer het verborgen werkbladen bevat.

## Optioneel een andere gespreksopslag aansluiten

Voor een gastapplicatie met een bestaande eigen gespreksstroom kun je [ChatDriver](../src/Chat/ChatDriver.php) vervangen in een serviceprovider. De standaarddriver dekt bovenstaande registraties, bijlagen en besluiten zelfstandig.

```php
$this->app->bind(
    \Hofmatic\AI\Chat\ChatDriver::class,
    \App\AI\ProjectChat::class,
);
```

`handle($user, $access, $command)` ontvangt de ingelogde gebruiker, de actuele rechten en de gevalideerde aanvraag. Machtig waar nodig apart met `->allow('upload', $allowed)` en `->allow('decide', $allowed)`. Saldo blijft via de SDK lopen. De projectdriver bepaalt welke aanvragen binnen de huidige opdracht geldig zijn.

| Actie | Invoer |
|---|---|
| `open` | Zonder `id` een leeg gesprek, anders het eigen gesprek met die UUID |
| `send` | `message`, eventueel `id`, `revision` en `files` |
| `refresh` | `id` van de lopende opdracht in de lokale chat |
| `steer` | `id`, `revision`, `message` en eventueel `files` |
| `cancel` en `resume` | `id` en `revision` |
| `decide` | `id`, `revision`, `decision` en eventueel `selection` met geselecteerde regel-ID's |

Elke actie behalve openen en verversen heeft een `request_id` voor herhaling. Koppel elk gesprek serverzijdig aan de gebruiker en de organisatie. Controleer bij een besluit de actuele revisie, het bijbehorende open besluit, de toegestane keuzes en alle geselecteerde regels. Controleer ook bestandstypen, omvang en bestemming volgens je productbeleid. De Blade-chat accepteert maximaal tien bestanden van elk 10 MiB per keer.

Geef een array terug met `history`, aflopend op `updated_at`, en `thread`. Gebruik `null` voor een nieuw gesprek. Onderstaand voorbeeld toont één voorstel.

```json
{
  "history": [{"id":"2d17e2f5-77ef-4969-95d8-6f7c52b12419","title":"Planning","updated_at":"2026-01-08T10:00:00Z"}],
  "thread": {
    "id":"2d17e2f5-77ef-4969-95d8-6f7c52b12419",
    "title":"Planning",
    "revision":3,
    "status":"waiting_for_review",
    "actions":["cancel"],
    "messages":[{"role":"user","text":"Kunnen we de planning aanpassen?"}],
    "decision":{
      "label":"Welke wijziging wil je goedkeuren?",
      "changes":[{"id":"a","label":"Starttijd","before":"09.00","after":"10.00"}],
      "choices":[{"id":"accept","label":"Goedkeuren","requires_selection":true},{"id":"deny","label":"Afwijzen"}]
    }
  }
}
```

Lever uitsluitend gegevens die de gebruiker nu mag zien. Houd bewijzen, API-referenties en sleutels op de server. Verhoog de revisie zodra het besluit verandert. Tijdens `queued`, `running` en `waiting_for_tool` ververst de chat automatisch. Met `actions: ["steer", "cancel"]` verschijnt bijsturen zodra de gebruiker typt. `progress` is een optionele leesbare voortgangstekst. Een antwoord heeft de rol `assistant`.

## Hergebruik vanuit React

Een eigen productinterface kan `ChatInput`, `History` en `Message` uit `vendor/hofmatic/ai-laravel/resources/chat/index.tsx` importeren. De host houdt dan zijn eigen routes, vormgeving, voortgang en goedkeuringsschermen. Gebruik één React-runtime.

Voor SDK-onderhoud staat de bron in `resources/chat`. Bouw met `npm install` en `npm run build` in die map en lever beide bestanden in `dist` mee. Met `HOFMATIC_CHAT_COMPONENT_DIR` kun je een extra doelmap voor de gedeelde React-componenten kiezen.
