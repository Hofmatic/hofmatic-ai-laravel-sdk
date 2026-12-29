<?php

declare(strict_types=1);

namespace Hofmatic\AI\Console;

use Hofmatic\AI\Registration\RegistrationRequired;
use Hofmatic\AI\Tools\Worker;
use Illuminate\Console\Command;
use Throwable;

final class Work extends Command
{
    protected $signature = 'hofmatic:work {--task= : Only handle calls for this task} {--limit=10 : Maximum calls per pass}';

    protected $description = 'Run one bounded pass of the outgoing HofmaticAI tool worker.';

    public function handle(Worker $worker): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false) {
            $this->error('Enter a whole number for the worker limit.');

            return self::INVALID;
        }

        try {
            $completed = $worker->runOnce($this->option('task'), $limit);
        } catch (RegistrationRequired $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('The HofmaticAI tool pass stopped. Review the connection and local tool before retrying.');

            return self::FAILURE;
        }

        $this->info("HofmaticAI acknowledged {$completed} tool outcomes.");

        return self::SUCCESS;
    }
}
