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
        $sent = 0;
        $queue->defer(static function () use (&$sent): void {
            ++$sent;
        });
        $queue->discard();
        $queue->release();

        $queue->defer(static function () use (&$sent): void {
            ++$sent;
        });
        $queue->reset();
        $queue->release();

        self::assertSame(0, $sent);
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
}
