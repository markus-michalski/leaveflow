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

use App\Application\Scheduler\ScheduledJobConfigManagerInterface;
use App\Domain\Entity\ScheduledJobConfig;
use App\Domain\Repository\ScheduledJobConfigRepository;
use App\Infrastructure\Console\ScheduledJobToggleCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(ScheduledJobToggleCommand::class)]
final class ScheduledJobToggleCommandTest extends TestCase
{
    #[Test]
    public function onEnablesTheNamedJob(): void
    {
        $manager = $this->createMock(ScheduledJobConfigManagerInterface::class);
        $manager->expects(self::once())->method('setEnabled')->with('year-transition', true);

        $tester = $this->tester($manager);
        $exit = $tester->execute(['action' => 'on', 'name' => 'year-transition']);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('Job "year-transition" is now enabled.', $tester->getDisplay());
    }

    #[Test]
    public function offDisablesTheNamedJob(): void
    {
        $manager = $this->createMock(ScheduledJobConfigManagerInterface::class);
        $manager->expects(self::once())->method('setEnabled')->with('approval-escalation-check', false);

        $tester = $this->tester($manager);
        $exit = $tester->execute(['action' => 'off', 'name' => 'approval-escalation-check']);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('is now disabled.', $tester->getDisplay());
    }

    #[Test]
    public function onWithoutNameFailsWithoutToggling(): void
    {
        $manager = $this->createMock(ScheduledJobConfigManagerInterface::class);
        $manager->expects(self::never())->method('setEnabled');

        $tester = $this->tester($manager);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'on']));
        self::assertStringContainsString('Job name required', $tester->getDisplay());
    }

    #[Test]
    public function unknownActionFails(): void
    {
        $manager = $this->createMock(ScheduledJobConfigManagerInterface::class);
        $manager->expects(self::never())->method('setEnabled');

        $tester = $this->tester($manager);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'restart']));
        self::assertStringContainsString('Unknown action "restart"', $tester->getDisplay());
    }

    #[Test]
    public function listShowsTheConfiguredJobs(): void
    {
        $repository = $this->createStub(ScheduledJobConfigRepository::class);
        $repository->method('findAllOrdered')->willReturn([
            new ScheduledJobConfig('year-transition', true),
            new ScheduledJobConfig('entitlement-expiry-check', false),
        ]);

        $tester = $this->tester($this->createStub(ScheduledJobConfigManagerInterface::class), $repository);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'list']));
        self::assertMatchesRegularExpression('/year-transition\s+on/', $tester->getDisplay());
        self::assertMatchesRegularExpression('/entitlement-expiry-check\s+off/', $tester->getDisplay());
    }

    #[Test]
    public function listWithoutJobsSaysSo(): void
    {
        $repository = $this->createStub(ScheduledJobConfigRepository::class);
        $repository->method('findAllOrdered')->willReturn([]);

        $tester = $this->tester($this->createStub(ScheduledJobConfigManagerInterface::class), $repository);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'list']));
        self::assertStringContainsString('No scheduled-job configs persisted yet', $tester->getDisplay());
    }

    private function tester(
        ScheduledJobConfigManagerInterface $manager,
        ?ScheduledJobConfigRepository $repository = null,
    ): CommandTester {
        return new CommandTester(new ScheduledJobToggleCommand(
            $repository ?? $this->createStub(ScheduledJobConfigRepository::class),
            $manager,
        ));
    }
}
