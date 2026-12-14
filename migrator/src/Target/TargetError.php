<?php

declare(strict_types=1);

namespace Cmk\Migrator\Target;

/** A record the target refused (validation). Not retried: it goes to the failures table. */
final class TargetError extends \RuntimeException
{
}
