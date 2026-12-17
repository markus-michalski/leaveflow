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

namespace App\Tests\Unit\Infrastructure\Console;

use App\Application\Entitlement\YearTransitionEntry;
use App\Application\Entitlement\YearTransitionServiceInterface;
use App\Application\Entitlement\YearTransitionStatus;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\Location;
use App\Domain\ValueObject\WorkSchedule;
use App\Infrastructure\Console\YearTransitionCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(YearTransitionCommand::class)]
final class YearTransitionCommandTest extends TestCase
{
    #[Test]
    public function passesTheGivenYearToTheService(): void
    {
        $service = $this->createMock(YearTransitionServiceInterface::class);
        $service->expects(self::once())->method('transition')->with(2025, false)->willReturn([]);

        $tester = new CommandTester(new YearTransitionCommand($service, new MockClock('2026-06-15 12:00:00')));
        $exit = $tester->execute(['--year' => '2025']);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('2025 → 2026', $tester->getDisplay());
    }

    #[Test]
    public function dryRunIsForwardedToTheService(): void
    {
        $service = $this->createMock(YearTransitionServiceInterface::class);
        $service->expects(self::once())->method('transition')->with(2025, true)->willReturn([]);

        $tester = new CommandTester(new YearTransitionCommand($service, new MockClock('2026-06-15 12:00:00')));
        $tester->execute(['--year' => '2025', '--dry-run' => true]);

        self::assertStringContainsString('(dry run)', $tester->getDisplay());
    }

    #[Test]
    public function defaultsToTheYearBeforeTheClocksYear(): void
    {
        $service = $this->createMock(YearTransitionServiceInterface::class);
        $service->expects(self::once())->method('transition')->with(2030, false)->willReturn([]);

        $tester = new CommandTester(new YearTransitionCommand($service, new MockClock('2031-01-02 03:00:00')));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    #[Test]
    public function reportsCreatedEntries(): void
    {
        $company = new Company('Acme GmbH');
        $employee = new Employee(
            company: $company,
            fullName: 'Jane Doe',
            employeeNumber: 'EMP-001',
            location: new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin'),
            workSchedule: WorkSchedule::standardFullTime(),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
            user: null,
        );
        $service = $this->createStub(YearTransitionServiceInterface::class);
        $service->method('transition')->willReturn([new YearTransitionEntry($employee, 16.0, YearTransitionStatus::Created)]);

        $tester = new CommandTester(new YearTransitionCommand($service, new MockClock('2026-06-15 12:00:00')));
        $tester->execute(['--year' => '2025']);

        self::assertStringContainsString('Jane Doe', $tester->getDisplay());
        self::assertStringContainsString('16.00', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidYears(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'trailing characters' => ['2025x'];
        yield 'zero' => ['0'];
        yield 'two digits' => ['25'];
        yield 'negative' => ['-2025'];
        yield 'empty' => [''];
        yield 'trailing newline' => ["2025\n"];
    }

    #[Test]
    #[DataProvider('invalidYears')]
    public function rejectsAnInvalidYearWithoutCallingTheService(string $year): void
    {
        $service = $this->createMock(YearTransitionServiceInterface::class);
        $service->expects(self::never())->method('transition');

        $tester = new CommandTester(new YearTransitionCommand($service, new MockClock('2026-06-15 12:00:00')));
        $exit = $tester->execute(['--year' => $year]);

        self::assertSame(Command::INVALID, $exit);
        self::assertStringContainsString('four-digit year', $tester->getDisplay());
    }

    #[Test]
    public function serviceErrorsMakeTheCommandFail(): void
    {
        $service = $this->createStub(YearTransitionServiceInterface::class);
        $service->method('transition')->willThrowException(new \InvalidArgumentException('Year out of range.'));

        $tester = new CommandTester(new YearTransitionCommand($service, new MockClock('2026-06-15 12:00:00')));

        self::assertSame(Command::FAILURE, $tester->execute(['--year' => '2025']));
        self::assertStringContainsString('Year out of range.', $tester->getDisplay());
    }
}
