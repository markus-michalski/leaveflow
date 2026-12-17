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

namespace App\Application\Notification;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds outbound messages (Slack, Teams) until the change they announce has
 * been written to the database.
 *
 * Workflow listeners run while the decision is still unsaved. A message they
 * send right away could announce a decision that a failing flush then throws
 * away. They defer the send here instead; a Doctrine listener releases the
 * queue after a successful flush and discards it when the EntityManager is
 * cleared or closed (which happens on a failed transaction).
 */
final class AfterFlushQueue implements ResetInterface
{
    /** @var list<\Closure(): void> */
    private array $pending = [];

    /**
     * @param \Closure(): void $send
     */
    public function defer(\Closure $send): void
    {
        $this->pending[] = $send;
    }

    public function release(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $send) {
            $send();
        }
    }

    public function discard(): void
    {
        $this->pending = [];
    }

    public function reset(): void
    {
        $this->discard();
    }
}
