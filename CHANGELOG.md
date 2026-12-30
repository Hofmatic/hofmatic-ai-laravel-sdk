# HofmaticAI Laravel SDK

## 1.3.0 · 30 december 2026

- Geef bij een leestool optioneel met `pagination` aan waar de startpositie en paginagrootte in de invoer staan. Bestaande registraties blijven ongewijzigd. Zie [paginering](docs/tools.md#paginering).

## 1.2.0 · 29 december 2026

- Registreer een Laravel-toepassing met `php artisan migrate` en `php artisan hofmatic-ai:setup`. Na eenmalige goedkeuring in het klantenpaneel vernieuwt de SDK zelf de tijdelijke toegang voor de worker.
- De SDK bewaart de privésleutel, identiteit en tijdelijke toegang versleuteld in de eigen database. Bij vervanging van de primaire API-sleutel op dezelfde koppeling behoud je na de setup de geregistreerde identiteit en de gesprekken.
- Bestaande handmatig geconfigureerde workers blijven ondersteund. Zie [registratie en herstel](docs/configuratie.md#de-worker-en-persoonlijke-besluiten-registreren).

## 1.1.0 · 24 december 2026

- De standaardchat ontdekt geregistreerde leestools, modelacties en voorstellen. Persoonlijke besluiten, workerafhandeling, bijlagen en bijsturen werken via de SDK. Zie [verbinding en rechten](docs/chat.md).

- Optionele Laravel-chat met pagina, Blade-componenten, zoekbare gesprekken en afzonderlijke rechten voor chat en saldo. Zie [Chat in je applicatie](docs/chat.md).
- Herbruikbare React-componenten voor producten met een eigen taak- en goedkeuringsstroom.

- Een gereserveerde worker kan met `Client::publicSource()` een voorbereide openbare bron ophalen en de oorspronkelijke pdf controleren.

- Eloquent-modellen aanmelden met `HasHofmaticAI` en `AiModel`. De SDK maakt leestools voor de bestaande worker.
- Aanmaken, bewerken en eigen acties met `AiAction` na persoonlijke goedkeuring. Zie [Eloquent-modellen en acties](docs/modellen.md) voor de optionele migratie.
- Met `php artisan hofmatic:discover` lokale suggesties bekijken.

## 1.0.0 · 19 december 2026

Eerste versie voor Laravel 13, PHP `^8.4` en HofmaticAI API v1. De code en documentatie zijn beschikbaar onder de [MIT-licentie](LICENSE).

- **Opdrachten** starten, volgen, bijsturen, annuleren en hervatten. Je kunt antwoorden als gestructureerde gegevens ophalen.
- **Gesprekken en agents** gebruiken met een expliciet gespreks-ID en een agentprofiel.
- **Goedkeuringen** opvragen, een persoonlijk besluit doorgeven en de ontvangst bevestigen.
- **Documenten** per bronversie registreren en uploaden. Resultaatbestanden zijn als stream beschikbaar.
- **Tools en events** koppelen aan Laravel via een lokale worker en een hervatbare reeks gebeurtenissen.
- **Tegoed** opvragen en de verbinding controleren met `php artisan hofmatic:check`.

[Installatie](README.md#installatie) · [Quickstart](docs/quickstart.md) · [Alle hoofdstukken](README.md#handleiding) · [REST-voorbeeld](examples/rest-context.md)
