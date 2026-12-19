<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use InvalidArgumentException;
use SensitiveParameter;

final readonly class DecisionProof
{
    public function __construct(
        #[SensitiveParameter] private string $payload,
        #[SensitiveParameter] private string $signature,
    ) {
        if (! preg_match('#\A[A-Za-z0-9+/]+={0,2}\z#', $payload)
            || ! preg_match('#\A[A-Za-z0-9+/]+={0,2}\z#', $signature)) {
            throw new InvalidArgumentException('A personal decision requires a complete proof from its trusted issuer.');
        }
    }

    public function toArray(): array
    {
        return ['proof' => ['payload' => $this->payload, 'signature' => $this->signature]];
    }

    public function header(): string
    {
        return $this->payload.'.'.$this->signature;
    }
}
