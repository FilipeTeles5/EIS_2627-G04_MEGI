<?php
declare(strict_types=1);

namespace Movio\Services;

use RuntimeException;

// Signals validation or storage failures for proof-of-delivery files.
final class EpodStorageException extends RuntimeException
{
}
