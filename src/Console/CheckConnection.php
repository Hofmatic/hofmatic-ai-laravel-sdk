<?php

declare(strict_types=1);

namespace Hofmatic\AI\Console;

use Hofmatic\AI\Client;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Hofmatic\AI\Exceptions\TransportException;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class CheckConnection extends Command
{
    protected $signature = 'hofmatic:check';

    protected $description = 'Check the configured HofmaticAI connection and API permissions.';

    public function handle(Client $client): int
    {
        try {
            $this->output->writeln(json_encode($client->get('context'), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), $this->output::OUTPUT_RAW);
        } catch (ApiException|ProtocolException|TransportException|InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
