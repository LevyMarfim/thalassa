<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The upload form's backing data. Parsing and validation happen in
 * UserDataImporter, because the file content, not the upload itself, decides
 * whether the import can run.
 */
final class UserDataImport
{
    public function __construct(
        public ?UploadedFile $file = null,
        public ?string $currentPassword = null,
    ) {
    }
}
