<?php

declare(strict_types=1);

namespace Hofmatic\AI\Exceptions;

use RuntimeException;

final class TransportException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The HofmaticAI request could not be completed. Its outcome may be unknown.');
    }
}
