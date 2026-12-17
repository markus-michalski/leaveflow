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

namespace App\Tests\Unit\Application\Company;

use App\Application\Company\CurrentCompanyResolver;
use App\Domain\Entity\Company;
use App\Domain\Repository\CompanyRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CurrentCompanyResolver::class)]
final class CurrentCompanyResolverTest extends TestCase
{
    #[Test]
    public function returnsTheConfiguredCompany(): void
    {
        $company = $this->createStub(Company::class);
        $repository = $this->createStub(CompanyRepository::class);
        $repository->method('findOneBy')->willReturn($company);

        self::assertSame($company, (new CurrentCompanyResolver($repository))->require());
    }

    #[Test]
    public function failsWhenNoCompanyIsConfigured(): void
    {
        $repository = $this->createStub(CompanyRepository::class);
        $repository->method('findOneBy')->willReturn(null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No company configured.');

        (new CurrentCompanyResolver($repository))->require();
    }
}
