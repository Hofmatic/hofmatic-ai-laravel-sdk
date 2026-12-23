<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use RuntimeException;

/** The host is replacing the claim due to a change in the task. */
final class ToolSuperseded extends RuntimeException {}
