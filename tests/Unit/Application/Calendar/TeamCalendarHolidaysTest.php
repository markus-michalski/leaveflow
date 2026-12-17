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

namespace App\Tests\Unit\Application\Calendar;

use App\Application\Calendar\TeamCalendarHolidays;
use App\Domain\Calculator\HolidayCalculator;
use App\Domain\Entity\Company;
use App\Domain\Entity\CompanyHoliday;
use App\Domain\Repository\CompanyHolidayRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TeamCalendarHolidaysTest extends TestCase
{
    #[Test]
    public function listsNationalHolidaysOfThreeYearsAndCompanyHolidaysOnOtherDates(): void
    {
        $company = new Company('Acme GmbH', 30);
        $holidays = $this->holidays($company, [
            2026 => [
                new CompanyHoliday($company, new \DateTimeImmutable('2026-12-24'), 'Heiligabend'),
                // Same date as a national holiday (Tag der Deutschen Einheit): the national entry wins.
                new CompanyHoliday($company, new \DateTimeImmutable('2026-10-03'), 'Betriebsfest'),
            ],
        ]);

        $result = $holidays->forCompany($company);
        $byDate = array_column($result, 'name', 'date');

        self::assertSame('Heiligabend', $byDate['2026-12-24']);
        self::assertNotSame('Betriebsfest', $byDate['2026-10-03']);
        self::assertCount(\count($result), $byDate, 'No date may appear twice.');
        self::assertArrayHasKey('2025-01-01', $byDate);
        self::assertArrayHasKey('2027-01-01', $byDate);
        self::assertArrayNotHasKey('2028-01-01', $byDate);
    }

    #[Test]
    public function companyHolidaysOfTheNeighbouringYearsAreIncluded(): void
    {
        $company = new Company('Acme GmbH', 30);
        $holidays = $this->holidays($company, [
            2025 => [new CompanyHoliday($company, new \DateTimeImmutable('2025-11-14'), 'Brückentag')],
            2027 => [new CompanyHoliday($company, new \DateTimeImmutable('2027-05-07'), 'Firmenlauf')],
        ]);

        $byDate = array_column($holidays->forCompany($company), 'name', 'date');

        self::assertSame('Brückentag', $byDate['2025-11-14']);
        self::assertSame('Firmenlauf', $byDate['2027-05-07']);
    }

    /**
     * @param array<int, list<CompanyHoliday>> $byYear
     */
    private function holidays(Company $company, array $byYear): TeamCalendarHolidays
    {
        $repository = $this->createStub(CompanyHolidayRepository::class);
        $repository->method('findByCompanyAndYear')->willReturnCallback(
            static fn (Company $c, int $year): array => $byYear[$year] ?? [],
        );
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new TeamCalendarHolidays(
            new HolidayCalculator(),
            $repository,
            $translator,
            new MockClock('2026-06-15 12:00:00'),
        );
    }
}
