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

namespace App\Application\Onboarding;

use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;

/**
 * First-run bootstrap: creates the Company and its first local admin in a
 * single flush, so a failure leaves neither behind. The caller validates
 * the input and makes sure no company exists yet.
 */
final readonly class InitialSetupService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserProvisioningServiceInterface $provisioning,
    ) {
    }

    public function setUp(string $companyName, string $adminEmail, string $adminPassword): Company
    {
        $company = new Company($companyName);
        $this->entityManager->persist($company);
        $this->provisioning->provisionLocal($company, $adminEmail, UserRole::Admin, $adminPassword);
        $this->entityManager->flush();

        return $company;
    }
}
