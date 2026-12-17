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

namespace App\Infrastructure\Scheduler;

use App\Application\Employee\ExitDeactivationCheckMessage;
use App\Application\Entitlement\YearTransitionMessage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Maintenance crons — non-notification scheduled jobs (#35 phase 1).
 *
 * Kept separate from {@see NotificationSchedule} for clarity: notifications
 * dispatch user-facing emails on minute/hourly cadence, maintenance runs
 * at low frequency and mutates entitlement/balance state. Different worker
 * transport so a backed-up notification queue can't delay year-end work.
 *
 * Currently scheduled:
 * - YearTransition — January 1st at 01:00, rolls remaining Regular balances
 *   from year N-1 into Carryover entries for year N. Idempotent against
 *   repeated firings (existing carryovers are skipped).
 * - ExitDeactivationCheck — daily 07:00, finds employees whose exit date has
 *   been reached and deactivates their user accounts (#81, #82).
 *
 * Worker: `php bin/console messenger:consume scheduler_maintenance`.
 *
 * Stateful and locked: the last run is kept in the cache, so a worker that
 * starts after a due time (restart, short outage) still runs the
 * missed job once; the lock lets only one worker at a time generate
 * messages, so parallel workers do not run a job twice.
 */
#[AsSchedule('maintenance')]
final class MaintenanceSchedule implements ScheduleProviderInterface
{
    private ?Schedule $schedule = null;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LockFactory $lockFactory,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return $this->schedule ??= (new Schedule())
            ->stateful($this->cache)
            ->lock($this->lockFactory->createLock('scheduler_maintenance'))
            ->processOnlyLastMissedRun(true)
            ->add(
                // Minute=0, Hour=1, Day-of-month=1, Month=1, Day-of-week=*
                // → "January 1st at 01:00 every year".
                RecurringMessage::cron('0 1 1 1 *', new YearTransitionMessage()),
                RecurringMessage::cron('0 7 * * *', new ExitDeactivationCheckMessage()),
            );
    }
}
