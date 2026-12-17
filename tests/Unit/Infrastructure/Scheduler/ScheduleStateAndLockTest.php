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

namespace App\Tests\Unit\Infrastructure\Scheduler;

use App\Application\Entitlement\YearTransitionMessage;
use App\Application\Notification\ApprovalEscalationCheckMessage;
use App\Infrastructure\Scheduler\MaintenanceSchedule;
use App\Infrastructure\Scheduler\NotificationSchedule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The schedules keep their state in a cache and hold a lock, so that a
 * worker restart does not lose a due tick and two workers do not run the
 * same job twice.
 */
#[CoversClass(MaintenanceSchedule::class)]
#[CoversClass(NotificationSchedule::class)]
final class ScheduleStateAndLockTest extends TestCase
{
    private ArrayAdapter $cache;
    private LockFactory $lockFactory;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    #[Test]
    public function yearTransitionMissedDuringARestartIsRunAfterwards(): void
    {
        $clock = new MockClock('2026-12-31 23:58:00', 'Europe/Berlin');

        // First worker: starts before midnight, then stops (cron restart).
        $first = $this->generator(new MaintenanceSchedule($this->cache, $this->lockFactory), 'maintenance', $clock);
        self::assertSame([], $this->collect($first));
        unset($first);
        gc_collect_cycles();

        // No worker runs at 01:00. The next one starts at 01:05.
        $clock->modify('2027-01-01 01:05:00');
        $second = $this->generator(new MaintenanceSchedule($this->cache, $this->lockFactory), 'maintenance', $clock);

        $messages = $this->collect($second);

        self::assertCount(1, array_filter($messages, static fn (object $m): bool => $m instanceof YearTransitionMessage));
    }

    #[Test]
    public function twoWorkersOnTheSameStateDoNotRunTheSameTickTwice(): void
    {
        $clock = new MockClock('2026-12-17 09:59:00', 'Europe/Berlin');

        $workerA = $this->generator(new NotificationSchedule($this->cache, $this->lockFactory), 'notifications', $clock);
        $workerB = $this->generator(new NotificationSchedule($this->cache, $this->lockFactory), 'notifications', $clock);
        $this->collect($workerA);
        $this->collect($workerB);

        $clock->modify('2026-12-17 10:00:30');
        $messages = [...$this->collect($workerA), ...$this->collect($workerB)];

        self::assertCount(1, array_filter($messages, static fn (object $m): bool => $m instanceof ApprovalEscalationCheckMessage));
    }

    #[Test]
    public function aWorkerThatCannotTakeTheLockGeneratesNothing(): void
    {
        $clock = new MockClock('2026-12-17 09:59:00', 'Europe/Berlin');

        // Another worker (any process sharing the store) already holds the lock.
        $otherWorkersLock = $this->lockFactory->createLock('scheduler_notifications');
        self::assertTrue($otherWorkersLock->acquire());

        $worker = $this->generator(new NotificationSchedule($this->cache, $this->lockFactory), 'notifications', $clock);
        $this->collect($worker);
        $clock->modify('2026-12-17 10:00:30');

        self::assertSame([], $this->collect($worker), 'Without the lock, parallel workers would both run the job.');
    }

    #[Test]
    public function aLongOutageRunsAnHourlyJobOnlyOnce(): void
    {
        $clock = new MockClock('2026-12-17 09:00:30', 'Europe/Berlin');
        $first = $this->generator(new NotificationSchedule($this->cache, $this->lockFactory), 'notifications', $clock);
        $this->collect($first);
        unset($first);
        gc_collect_cycles();

        // No worker for five hours; the hourly job was due five times.
        $clock->modify('2026-12-17 14:30:00');
        $second = $this->generator(new NotificationSchedule($this->cache, $this->lockFactory), 'notifications', $clock);

        $messages = $this->collect($second);

        self::assertCount(1, array_filter($messages, static fn (object $m): bool => $m instanceof ApprovalEscalationCheckMessage));
    }

    private function generator(ScheduleProviderInterface $provider, string $name, MockClock $clock): MessageGenerator
    {
        return new MessageGenerator($provider, $name, $clock);
    }

    /**
     * @return list<object>
     */
    private function collect(MessageGenerator $generator): array
    {
        $messages = [];
        foreach ($generator->getMessages() as $message) {
            $messages[] = $message;
        }

        return $messages;
    }
}
