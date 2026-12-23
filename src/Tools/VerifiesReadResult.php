<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

/** Read-only tools may recheck the complete projection just before delivery. */
interface VerifiesReadResult
{
    public function stillVisible(ToolCall $call, array $result): bool;
}
