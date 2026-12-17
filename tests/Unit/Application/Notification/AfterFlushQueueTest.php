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

namespace App\Tests\Unit\Application\Notification;

use App\Application\Notification\AfterFlushQueue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(AfterFlushQueue::class)]
final class AfterFlushQueueTest extends TestCase
{
    #[Test]
    public function releaseRunsDeferredSendsOnceInOrder(): void
    {
        $queue = new AfterFlushQueue();
        $calls = [];
        $queue->defer(static function () use (&$calls): void {
            $calls[] = 'first';
        });
        $queue->defer(static function () use (&$calls): void {
            $calls[] = 'second';
        });

        $queue->release();
        $queue->release();

        self::assertSame(['first', 'second'], $calls);
    }

    #[Test]
    public function discardAndResetDropPendingSends(): void
    {
        $queue = new AfterFlushQueue();
        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });
        $queue->discard();
        $queue->release();

        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });
        $queue->reset();
        $queue->release();

        self::assertCount(0, $sent);
    }

    #[Test]
    public function anAbandonedHoldDoesNotBlockLaterMessages(): void
    {
        $queue = new AfterFlushQueue();
        /** @var \ArrayObject<int, string> $calls */
        $calls = new \ArrayObject();

        $queue->hold();
        $queue->defer(static function () use ($calls): void {
            $calls[] = 'dropped';
        });
        $queue->abandonHeld();

        $queue->defer(static function () use ($calls): void {
            $calls[] = 'later';
        });
        $queue->release();

        self::assertSame(['later'], $calls->getArrayCopy());
    }

    #[Test]
    public function inDebugModeTheFirstFailureIsThrownAfterAllSendsHaveRun(): void
    {
        $queue = new AfterFlushQueue(null, true);
        /** @var \ArrayObject<int, string> $calls */
        $calls = new \ArrayObject();
        $queue->defer(static function (): void {
            throw new \RuntimeException('template missing');
        });
        $queue->defer(static function () use ($calls): void {
            $calls[] = 'second';
        });

        try {
            $queue->release();
            self::fail('Debug mode must rethrow the failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('template missing', $e->getMessage());
        }

        self::assertSame(['second'], $calls->getArrayCopy());
    }

    #[Test]
    public function aSendDeferredDuringReleaseWaitsForTheNextRelease(): void
    {
        $queue = new AfterFlushQueue();
        /** @var \ArrayObject<int, string> $calls */
        $calls = new \ArrayObject();
        $queue->defer(static function () use ($queue, $calls): void {
            $calls[] = 'outer';
            $queue->defer(static function () use ($calls): void {
                $calls[] = 'inner';
            });
        });

        $queue->release();
        self::assertSame(['outer'], $calls->getArrayCopy());

        $queue->release();
        self::assertSame(['outer', 'inner'], $calls->getArrayCopy());
    }

    #[Test]
    public function aHeldQueueReleasesNothingUntilTheTransactionHasCommitted(): void
    {
        $queue = new AfterFlushQueue();
        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });

        $queue->hold();
        // Doctrine fires postFlush inside the transaction, before the COMMIT.
        $queue->release();
        self::assertCount(0, $sent);

        $queue->releaseHeld();
        self::assertCount(1, $sent);
    }

    #[Test]
    public function abandoningAHeldQueueDropsWhatTheFailedTransactionQueued(): void
    {
        $queue = new AfterFlushQueue();
        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $queue->hold();
        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });

        $queue->abandonHeld();
        $queue->release();

        self::assertCount(0, $sent);
    }

    #[Test]
    public function nestedHoldsReleaseOnlyWhenTheOutermostIsDone(): void
    {
        $queue = new AfterFlushQueue();
        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });

        $queue->hold();
        $queue->hold();
        $queue->releaseHeld();
        self::assertCount(0, $sent);

        $queue->releaseHeld();
        self::assertCount(1, $sent);
    }

    #[Test]
    public function aFailingSendIsLoggedAndDoesNotStopTheOthers(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $queue = new AfterFlushQueue($logger);
        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $queue->defer(static function (): void {
            throw new \RuntimeException('Slack is down');
        });
        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });

        $queue->release();

        self::assertCount(1, $sent);
    }

    #[Test]
    public function resetAlsoClearsLeftOverHolds(): void
    {
        $queue = new AfterFlushQueue();
        $queue->hold();
        $queue->reset();

        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $queue->defer(static function () use ($sent): void {
            $sent[] = true;
        });
        $queue->release();

        self::assertCount(1, $sent);
    }
}
