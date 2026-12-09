<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Backs the admin-only form that restores a full database dump. The checkbox
 * makes the destructive nature of the action explicit before the controller
 * replaces the schema.
 */
final class DatabaseDumpImport
{
    public function __construct(
        public ?UploadedFile $file = null,
        public ?string $currentPassword = null,
        public bool $confirm = false,
    ) {
    }
}
