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

namespace App\Tests\Unit\Domain\Entity;

use App\Domain\Entity\Company;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Company::class)]
final class CompanyTest extends TestCase
{
    #[Test]
    public function storesNameAndRetentionPeriod(): void
    {
        $company = new Company('Acme GmbH', 24);

        self::assertSame('Acme GmbH', $company->getName());
        self::assertSame(24, $company->getRetentionPeriodMonths());
    }

    #[Test]
    public function retentionPeriodDefaultsTo36Months(): void
    {
        $company = new Company('Acme GmbH');

        self::assertSame(36, $company->getRetentionPeriodMonths());
    }

    #[Test]
    public function nameCanBeRenamed(): void
    {
        $company = new Company('Old Name');
        $company->rename('New Name');

        self::assertSame('New Name', $company->getName());
    }

    #[Test]
    public function renameAcceptsANameOfMaximumLength(): void
    {
        $company = new Company('Old Name');
        $company->rename(str_repeat('ä', Company::NAME_MAX_LENGTH));

        self::assertSame(str_repeat('ä', Company::NAME_MAX_LENGTH), $company->getName());
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['   '])]
    public function renameRejectsABlankName(string $name): void
    {
        $company = new Company('Old Name');

        $this->expectException(\InvalidArgumentException::class);

        $company->rename($name);
    }

    #[Test]
    public function renameRejectsAnOverlongName(): void
    {
        $company = new Company('Old Name');

        $this->expectException(\InvalidArgumentException::class);

        $company->rename(str_repeat('a', Company::NAME_MAX_LENGTH + 1));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['   '])]
    public function constructorRejectsABlankName(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Company($name);
    }

    #[Test]
    public function constructorRejectsAnOverlongName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Company(str_repeat('a', Company::NAME_MAX_LENGTH + 1));
    }

    #[Test]
    public function idIsNullUntilPersisted(): void
    {
        $company = new Company('Acme GmbH');

        self::assertNull($company->getId());
    }
}
