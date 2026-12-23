<?php

declare(strict_types=1);

namespace Hofmatic\AI\Data;

/** One authorized observation, never a permission to execute a tool. */
final readonly class TaskSnapshot
{
    /** @param list<ApprovalRequest>|null $approvals */
    public function __construct(public Task $task, public ?array $progress, public ?array $approvals) {}
}
