<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace App\Domain\Enum;

enum UserRole: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Employee = 'employee';

    /** Symfony security roles, usable in attributes such as #[IsGranted]. */
    public const string ROLE_ADMIN = 'ROLE_ADMIN';
    public const string ROLE_MANAGER = 'ROLE_MANAGER';
    public const string ROLE_EMPLOYEE = 'ROLE_EMPLOYEE';

    public function asSymfonyRole(): string
    {
        return match ($this) {
            self::Admin => self::ROLE_ADMIN,
            self::Manager => self::ROLE_MANAGER,
            self::Employee => self::ROLE_EMPLOYEE,
        };
    }

    public function label(): string
    {
        return 'user.role.'.$this->value;
    }
}
