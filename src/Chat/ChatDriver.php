<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Illuminate\Contracts\Auth\Authenticatable;

/** Host integrations retain their own task binding, approvals, storage and tool policies. */
interface ChatDriver
{
    /** Return only conversations, messages and decisions visible to this actor now. */
    public function handle(Authenticatable $user, ChatPermissions $access, array $command): array;
}
