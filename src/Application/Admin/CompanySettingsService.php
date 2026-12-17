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

namespace App\Application\Admin;

use App\Domain\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the company settings changed under /admin/company/settings
 * (profile, logo, 2FA requirement, SSO, LDAP, Slack and Teams).
 *
 * The caller applies the settings through the Company's domain methods and
 * then saves them here.
 */
final readonly class CompanySettingsService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Writes the changes made to the company.
     */
    public function save(Company $company): void
    {
        $this->entityManager->flush();
    }
}
