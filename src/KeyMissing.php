<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/** The configuration is encrypted, but secret.key.php is missing or does not match it: only the recovery key helps. */
final class KeyMissing extends RuntimeException
{
}
