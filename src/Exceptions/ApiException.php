<?php

declare(strict_types=1);

namespace Hofmatic\AI\Exceptions;

use RuntimeException;

final class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly int $attemptsMade = 1,
    ) {
        parent::__construct("HofmaticAI returned HTTP {$status}.", $status);
    }

    public function isTemporary(): bool
    {
        return in_array($this->status, [408, 429, 502, 503, 504], true);
    }
}
