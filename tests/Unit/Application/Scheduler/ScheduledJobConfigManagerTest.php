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

namespace App\Tests\Unit\Application\Scheduler;

use App\Application\Scheduler\ScheduledJobConfigManager;
use App\Domain\Entity\ScheduledJobConfig;
use App\Domain\Enum\ScheduledJobRunStatus;
use App\Domain\Repository\ScheduledJobConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ScheduledJobConfigManager::class)]
#[AllowMockObjectsWithoutExpectations]
final class ScheduledJobConfigManagerTest extends TestCase
{
    private ScheduledJobConfigRepository&MockObject $repository;
    private EntityManagerInterface&MockObject $entityManager;
    private ManagerRegistry&MockObject $registry;
    private MockClock $clock;
    private ScheduledJobConfigManager $manager;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ScheduledJobConfigRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->registry = $this->createMock(ManagerRegistry::class);
        $this->clock = new MockClock('2027-01-01 01:00:00');
        $this->manager = new ScheduledJobConfigManager(
            $this->repository,
            $this->entityManager,
            $this->clock,
            $this->registry,
        );
    }

    #[Test]
    public function isEnabledDefaultsToTrueForUnknownJob(): void
    {
        // Unknown job names default to enabled — preserves existing behavior
        // for handlers shipped before their config row is seeded.
        $this->repository->method('findOneByName')->willReturn(null);

        self::assertTrue($this->manager->isEnabled('year-transition'));
    }

    #[Test]
    public function isEnabledReturnsConfiguredValue(): void
    {
        $config = new ScheduledJobConfig('year-transition', enabled: false);
        $this->repository->method('findOneByName')->willReturn($config);

        self::assertFalse($this->manager->isEnabled('year-transition'));
    }

    #[Test]
    public function markRunCreatesRowOnFirstContact(): void
    {
        $this->repository->method('findOneByName')->willReturn(null);

        $persisted = [];
        $this->entityManager
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            });
        $this->entityManager->expects(self::once())->method('flush');

        $this->manager->markRun('year-transition', ScheduledJobRunStatus::Success);

        self::assertCount(1, $persisted);
        self::assertInstanceOf(ScheduledJobConfig::class, $persisted[0]);
        self::assertSame('year-transition', $persisted[0]->getName());
        self::assertSame(ScheduledJobRunStatus::Success, $persisted[0]->getLastRunStatus());
    }

    #[Test]
    public function markRunUpdatesExistingRowAndFlushes(): void
    {
        $config = new ScheduledJobConfig('year-transition');
        $this->repository->method('findOneByName')->willReturn($config);
        $this->entityManager->expects(self::never())->method('persist');
        $this->entityManager->expects(self::once())->method('flush');

        $this->manager->markRun('year-transition', ScheduledJobRunStatus::Failure, 'oops');

        self::assertSame(ScheduledJobRunStatus::Failure, $config->getLastRunStatus());
        self::assertSame('oops', $config->getLastError());
        // Compare via formatted string to dodge tz mismatch between
        // MockClock's default UTC and the test machine's tz.
        self::assertSame('2027-01-01 01:00:00', $config->getLastRunAt()?->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function setEnabledTogglesAndFlushes(): void
    {
        $config = new ScheduledJobConfig('year-transition');
        $this->repository->method('findOneByName')->willReturn($config);

        $this->entityManager->expects(self::once())->method('flush');

        $this->manager->setEnabled('year-transition', false);

        self::assertFalse($config->isEnabled());
    }

    #[Test]
    public function setEnabledOnUnknownJobAutoCreatesRow(): void
    {
        $this->repository->method('findOneByName')->willReturn(null);

        $persisted = [];
        $this->entityManager
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            });
        $this->entityManager->expects(self::once())->method('flush');

        $this->manager->setEnabled('year-transition', false);

        self::assertCount(1, $persisted);
        self::assertInstanceOf(ScheduledJobConfig::class, $persisted[0]);
        self::assertFalse($persisted[0]->isEnabled());
    }

    #[Test]
    public function aFailureIsStillRecordedAfterAFailedFlushClosedTheEntityManager(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(false);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::once())->method('resetManager');
        $entityManager->expects(self::once())->method('flush');
        $config = new ScheduledJobConfig('year-transition');
        $this->repository->method('findOneByName')->willReturn($config);

        $manager = new ScheduledJobConfigManager($this->repository, $entityManager, $this->clock, $registry);
        $manager->markRun('year-transition', ScheduledJobRunStatus::Failure, 'flush failed');

        self::assertSame(ScheduledJobRunStatus::Failure, $config->getLastRunStatus());
    }

    #[Test]
    public function reportingAFailureNeverThrowsSoTheOriginalErrorSurvives(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('flush')->willThrowException(new \RuntimeException('database is gone'));
        $this->repository->method('findOneByName')->willReturn(new ScheduledJobConfig('year-transition'));

        $manager = new ScheduledJobConfigManager($this->repository, $entityManager, $this->clock, $this->registry);
        $manager->markRun('year-transition', ScheduledJobRunStatus::Failure, 'original');

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aFailureThatCannotBeRecordedIsLoggedWithTheJobName(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('flush')->willThrowException(new \RuntimeException('database is gone'));
        $this->repository->method('findOneByName')->willReturn(new ScheduledJobConfig('year-transition'));
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('could not be recorded'),
            self::callback(static fn (array $context): bool => 'year-transition' === $context['job']),
        );

        $manager = new ScheduledJobConfigManager($this->repository, $entityManager, $this->clock, $this->registry, $logger);
        $manager->markRun('year-transition', ScheduledJobRunStatus::Failure, 'original');
    }

    #[Test]
    public function reportingASuccessStillThrowsWhenSavingFails(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('flush')->willThrowException(new \RuntimeException('database is gone'));
        $this->repository->method('findOneByName')->willReturn(new ScheduledJobConfig('year-transition'));

        $manager = new ScheduledJobConfigManager($this->repository, $entityManager, $this->clock, $this->registry);

        $this->expectException(\RuntimeException::class);
        $manager->markRun('year-transition', ScheduledJobRunStatus::Success);
    }
}
