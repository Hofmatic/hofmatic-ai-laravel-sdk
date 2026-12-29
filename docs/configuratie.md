# Configuratie

[HofmaticAI Laravel SDK](../README.md#handleiding)

Stel de serveromgeving en time-outs in. Voor eigen tools registreer je de Laravel-toepassing eenmalig.

## De serviceprovider laden

Laravel ontdekt `HofmaticAIServiceProvider` via Composer. Controleer vanuit je projectmap of de opdrachten `hofmatic-ai:setup`, `hofmatic:check` en `hofmatic:work` geregistreerd zijn.

```shell
php artisan list
```

## Serverinstellingen

Gebruik het HTTPS-adres van de installatie zonder pad en de primaire API-sleutel voor deze toepassing.

```dotenv
HOFMATIC_AI_URL=https://voorbeeld.hofmaticapp.com
HOFMATIC_AI_KEY=vervang-door-je-taaksleutel
```

> De optie HOFMATIC_AI_ALLOW_INSECURE_HTTP is standaard uit. Gebruik deze uitsluitend voor een geïsoleerde lokale testserver zonder HTTPS.

## De worker en persoonlijke besluiten registreren

Kies voor de [chat](chat.md) **Chat met eigen tools**. Dit profiel bevat ook de rechten voor agents en persoonlijke besluiten. Voor alleen de registratie moet de primaire sleutel `tasks:write` en `toolsets:write` hebben en de koppeling `tool-calls:read`, `tool-calls:claim` en `tool-calls:complete` toestaan. Voor [losse tekstopdrachten](quickstart.md) volstaat **Basis**.

1. Zorg dat PHP Sodium actief is. Gebruik op alle servers dezelfde Laravel-database en dezelfde blijvende `APP_KEY`. Houd de serverklok gelijk met de werkelijke tijd.
2. Voer op je server `php artisan migrate` uit. De SDK laadt de migratie voor `hofmatic_ai_registrations` automatisch. Voor [modelvoorstellen](modellen.md) blijft de aparte migratie van toepassing.
3. Start `php artisan hofmatic-ai:setup`. De standaardnaam is Laravel. Kies eventueel met `--name="Planning"` een herkenbare toepassingsnaam van hoogstens 80 tekens, zonder persoonsgegevens.
4. Laat een beheerder in het Hofmatic klantenpaneel bij **API-sleutels** de lijst vernieuwen. Vergelijk bij de juiste koppeling de naam en de volledige herkenningscode van 16 tekens met de uitvoer op de server. Keur alleen een bekende, overeenkomende aanvraag goed. De worker kan vrijgegeven stappen ophalen, reserveren en afronden. Kies documentrechten alleen als je die nodig hebt. Besluiten van gebruikers blijven afzonderlijk vereist.
5. Voer `php artisan hofmatic-ai:setup` opnieuw uit en controleer of de koppeling actief is. Met `--wait=60` wacht de opdracht tussentijds op goedkeuring. Kies 0 tot 300 seconden. Bij een wachtende aanvraag kun je dezelfde opdracht veilig herhalen.

De SDK bewaart de privésleutel, de identiteit en het tijdelijke workertoken versleuteld. De primaire API-sleutel blijft in je serverconfiguratie. Bewaar een beveiligde back-up van de database en de bijbehorende Laravel-sleutel. Houd sleutels, bewijzen, headers en tokens uit logs, wachtrijberichten en de browser.

### Herstellen en intrekken

- **Onderbreking of herstart** — Herhaal de setup. Dezelfde registratie blijft in gebruik. De worker vernieuwt zijn autorisatie van maximaal vijf minuten ook in een langlopend proces.
- **Primaire sleutel vervangen** — Werk de serverconfiguratie bij, vernieuw de configuratiecache en herstart de processen. Voer de setup opnieuw uit. Alleen bij hetzelfde adres, dezelfde installatie, koppeling en omgeving blijft het sleutelpaar behouden.
- **Tijdelijk geblokkeerd** — Als de server het vernieuwen van de workerautorisatie weigert, controleer je de API-sleutel, de bevoegdheden en de serverklok. Voer de gewone setup uit. Die controleert de status met hetzelfde sleutelpaar. Gebruik hierbij geen `--reset`.
- **Weigering, intrekking of verloop** — Controleer de reden met de beheerder. Voer eerst de gewone setup uit om de actuele status op te halen. Gebruik daarna alleen voor een gewenste nieuwe aanvraag `php artisan hofmatic-ai:setup --reset`. Vergelijk de nieuwe code en laat de aanvraag opnieuw beoordelen. Een lopende of actieve registratie kun je hiermee niet vervangen.
- **Handmatige configuratie** — Bestaande installaties zonder databaseregistratie mogen hun expliciete worker- en [persoonlijke sleutels](chat.md) blijven gebruiken. Zodra een registratie in de database staat, valt de SDK bij een weigering of een andere URL of sleutel niet terug op die configuratie.

Voor eigen servercode geeft `app(\Hofmatic\AI\Registration\RegistrationManager::class)->ready()` alleen de lokale status voor het ingestelde adres en de primaire sleutel, zonder netwerkverzoek. De API controleert bij elke handeling de actuele rechten. Gebruik `identity()` voor de gekoppelde identiteit. Laat de SDK met `PersonalChannel` de bewijzen ondertekenen en laat de worker de tijdelijke autorisatie ophalen.

## Het configuratiebestand publiceren

Wil je de HTTP-instellingen wijzigen? Publiceer de configuratie eenmalig. Laravel leest je aanpassingen uit `config/hofmatic-ai.php`.

```shell
php artisan vendor:publish --tag=hofmatic-ai-config
```

## Time-outs en nieuwe pogingen

`connect_timeout` en `timeout` zijn seconden. De totale time-out per poging moet minstens gelijk zijn aan de verbindingstime-out. `attempts` telt de eerste poging mee en ligt tussen 1 en 5. De maximale wachttijd tussen pogingen ligt tussen 0 en 30.000 milliseconden.

```php
// Standaardwaarden in config/hofmatic-ai.php
return [
    'connect_timeout' => 3,
    'timeout' => 12,
    'attempts' => 2,
    'maximum_retry_delay_ms' => 1500,
];
```

> Pas de betreffende velden aan in het gepubliceerde bestand. Laat de URL en sleutels uit de serveromgeving komen.

## Configuratie vernieuwen

Maak tijdens lokale ontwikkeling de configuratiecache leeg. Bouw de cache opnieuw op als je installatie met gecachte configuratie werkt. Herstart langlopende workers na een sleutelwissel. Controleer vervolgens de actieve omgeving, installatie en rechten.

```shell
php artisan config:clear
php artisan hofmatic:check
```

[Volgende hoofdstuk · Client en façade →](client.md)
