<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Backs the admin-only form that changes another account's role.
 *
 * ROLE_USER is implicit in User::getRoles(), so the controller stores only the
 * administrator role when it is selected and no administrator role otherwise.
 */
final class UserRole
{
    public const string USER = 'ROLE_USER';
    public const string ADMIN = 'ROLE_ADMIN';

    public string $role = self::USER;
}
