<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Account;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The upload form's backing data. Nothing here is persisted: a valid upload is
 * parsed into an OfxDraft and the draft lives in the session until confirmation.
 */
final class OfxUpload
{
    public function __construct(
        #[Assert\NotBlank(message: 'Please choose an account.')]
        public ?Account $account = null,

        #[Assert\NotBlank(message: 'Please choose a default operation type.')]
        public ?string $operationTypeName = null,

        #[Assert\NotNull(message: 'Please choose an OFX file.')]
        public ?UploadedFile $file = null,
    ) {
    }
}
