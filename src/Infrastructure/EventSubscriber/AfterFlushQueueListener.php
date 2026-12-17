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

namespace App\Infrastructure\EventSubscriber;

use App\Application\Notification\AfterFlushQueue;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;

/**
 * Sends the messages held in AfterFlushQueue once Doctrine has written the
 * change, and drops them when the EntityManager is cleared (close() after a
 * failed transaction clears it too).
 */
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final readonly class AfterFlushQueueListener
{
    public function __construct(
        private AfterFlushQueue $queue,
    ) {
    }

    public function postFlush(): void
    {
        $this->queue->release();
    }

    public function onClear(): void
    {
        $this->queue->discard();
    }
}
