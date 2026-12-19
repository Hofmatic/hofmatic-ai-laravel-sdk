# Configuratie

[HofmaticAI Laravel SDK](../README.md#handleiding)

Stel de serveromgeving, time-outs en de afzonderlijke sleutel voor je worker in.

## De serviceprovider laden

Laravel ontdekt `HofmaticAIServiceProvider` via Composer. Controleer vanuit je projectmap of de opdrachten `hofmatic:check` en `hofmatic:work` geregistreerd zijn.

```shell
php artisan list hofmatic
```

## Serverinstellingen

Gebruik het HTTPS-adres van de installatie zonder pad. Geef de sleutel voor taken alleen de rechten die je applicatie nodig heeft. Voeg `HOFMATIC_AI_WORKER_KEY` alleen toe als je eigen tools uitvoert.

```dotenv
HOFMATIC_AI_URL=https://voorbeeld.hofmaticapp.com
HOFMATIC_AI_KEY=vervang-door-je-taaksleutel
HOFMATIC_AI_WORKER_KEY=vervang-door-je-workersleutel
```

> De optie HOFMATIC_AI_ALLOW_INSECURE_HTTP is standaard uit. Gebruik deze uitsluitend voor een geïsoleerde lokale testserver zonder HTTPS.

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
