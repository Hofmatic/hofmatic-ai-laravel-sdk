<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

use InvalidArgumentException;

final readonly class DocumentReference
{
    public function __construct(public string $id, public string $version)
    {
        if (trim($id) === '' || trim($version) === '') {
            throw new InvalidArgumentException('A document reference requires its ID and source version.');
        }
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'version' => $this->version];
    }
}
