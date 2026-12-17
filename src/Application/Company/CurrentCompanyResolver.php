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

namespace App\Application\Company;

use App\Domain\Entity\Company;
use App\Domain\Repository\CompanyRepository;

/**
 * LeaveFlow runs one company per installation; the setup wizard creates it.
 * Screens that work on "the" company resolve it here. Places that derive the
 * company from the logged-in principal (API token, import) keep doing so.
 */
final readonly class CurrentCompanyResolver
{
    public function __construct(
        private CompanyRepository $companyRepository,
    ) {
    }

    public function require(): Company
    {
        $company = $this->companyRepository->findOneBy([]);
        if (!$company instanceof Company) {
            throw new \LogicException('No company configured.');
        }

        return $company;
    }
}
