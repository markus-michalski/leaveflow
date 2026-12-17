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

namespace App\Application\Approval;

/**
 * Raised when a decision could not be saved because another request changed
 * the same leave request or entitlement at the same time. Nothing was saved;
 * the user can reload and try again.
 */
final class ApprovalConflictException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The leave request or entitlement was changed concurrently.', 0, $previous);
    }
}
