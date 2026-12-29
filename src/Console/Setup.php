<?php

declare(strict_types=1);

namespace Hofmatic\AI\Console;

use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Registration\RegistrationManager;
use Hofmatic\AI\Registration\RegistrationRequired;
use Illuminate\Console\Command;
use Throwable;

final class Setup extends Command
{
    protected $signature = 'hofmatic-ai:setup {--name=Laravel : Toepassingsnaam zonder persoonsgegevens}
        {--reset : Start een nieuwe aanvraag na weigering, intrekking of verloop}
        {--wait=0 : Maximaal aantal seconden wachten op goedkeuring (0-300)}';

    protected $description = 'Registreer deze Laravel-toepassing voor de HofmaticAI-worker en persoonlijke besluiten.';

    public function handle(RegistrationManager $manager): int
    {
        $wait = filter_var($this->option('wait'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 300]]);
        if ($wait === false) {
            $this->error('Kies voor --wait een geheel aantal seconden van 0 tot en met 300.');

            return self::INVALID;
        }
        try {
            $until = time() + $wait;
            $result = $manager->setup((string) $this->option('name'), (bool) $this->option('reset'));
            $this->line('Toepassing: '.\Symfony\Component\Console\Formatter\OutputFormatter::escape($result['name']));
            $this->line('Herkenningscode: '.substr($result['fingerprint'], 0, 16));
            if ($result['status'] === 'pending') {
                $this->info('Vergelijk naam en code in het Hofmatic klantenpaneel bij API-sleutels. Vernieuw de lijst en laat een beheerder de aanvraag goedkeuren.');
                $this->line('De worker mag vrijgegeven stappen ophalen, reserveren en afronden. Documentrechten zijn optioneel. Persoonlijke besluiten blijven vereist.');
            }
            while ($result['status'] === 'pending' && ($seconds = $until - time()) > 0) {
                sleep(min(5, $seconds));
                $result = $manager->setup((string) $this->option('name'));
            }
            if ($result['status'] === 'active') {
                $this->info('De HofmaticAI-koppeling is actief.');

                return self::SUCCESS;
            }
            if ($result['status'] === 'pending') {
                $this->warn('De aanvraag wacht op goedkeuring. Voer daarna php artisan hofmatic-ai:setup opnieuw uit.');

                return self::SUCCESS;
            }
            $this->error(match ($result['status']) {
                'revoked' => 'De registratie is ingetrokken.',
                'expired' => 'De aanvraag is verlopen.',
                default => 'De aanvraag is geweigerd.',
            });
            $this->line('Controleer de reden met de beheerder. Start zo nodig een nieuwe aanvraag met php artisan hofmatic-ai:setup --reset.');
        } catch (RegistrationRequired $error) {
            $this->error($error->getMessage());
        } catch (ApiException $error) {
            $this->error("De registratie is niet gelukt (HTTP {$error->status}). Controleer de API-sleutel, rechten en serverklok.");
        } catch (Throwable) {
            $this->error('Registreren is niet gelukt. Controleer het installatieadres, de database, APP_KEY en de verbinding.');
        }

        return self::FAILURE;
    }
}
