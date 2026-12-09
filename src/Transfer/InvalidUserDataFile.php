<?php

declare(strict_types=1);

namespace App\Transfer;

/**
 * Raised when an uploaded file is not a supported Thalassa export. The message
 * is shown to the user, so it must say what is wrong without exposing internals.
 */
final class InvalidUserDataFile extends \RuntimeException
{
}
