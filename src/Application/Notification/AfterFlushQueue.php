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

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds outbound messages (Slack, Teams, e-mail) until the change they
 * announce has been written to the database.
 *
 * Workflow listeners run while the decision is still unsaved. A message they
 * send right away could announce a decision that a failing flush then throws
 * away. They defer the send here instead; a Doctrine listener releases the
 * queue after a successful flush and discards it when the EntityManager is
 * cleared or closed (which happens on a failed transaction).
 *
 * A caller that wraps its flush in its own transaction holds the queue first.
 * Doctrine fires the flush event before the outer COMMIT, so a held queue
 * releases nothing until the caller has committed (releaseHeld) or given up
 * (abandonHeld).
 */
final class AfterFlushQueue implements ResetInterface
{
    /** @var list<\Closure(): void> */
    private array $pending = [];

    private int $holds = 0;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        #[Autowire('%kernel.debug%')]
        private readonly bool $rethrow = false,
    ) {
    }

    /**
     * @param \Closure(): void $send
     */
    public function defer(\Closure $send): void
    {
        $this->pending[] = $send;
    }

    /**
     * Sends everything that is waiting, unless a transaction holds the queue.
     * One failing send does not stop the others: the change is already saved,
     * so a broken notification channel must not turn into an error for the user.
     * In debug mode (development, tests) the first failure is thrown once all
     * sends have run, so a broken template or wiring gap still fails loudly.
     */
    public function release(): void
    {
        if ($this->holds > 0) {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];

        $first = null;
        foreach ($pending as $send) {
            try {
                $send();
            } catch (\Throwable $e) {
                $this->logger?->error('A deferred notification could not be sent.', ['exception' => $e]);
                $first ??= $e;
            }
        }

        if ($this->rethrow && null !== $first) {
            throw $first;
        }
    }

    public function hold(): void
    {
        ++$this->holds;
    }

    /** The held transaction committed: send what it queued. */
    public function releaseHeld(): void
    {
        $this->holds = max(0, $this->holds - 1);
        $this->release();
    }

    /** The held transaction failed: drop what it queued. */
    public function abandonHeld(): void
    {
        $this->holds = max(0, $this->holds - 1);
        $this->discard();
    }

    public function discard(): void
    {
        $this->pending = [];
    }

    public function reset(): void
    {
        $this->pending = [];
        $this->holds = 0;
    }
}
