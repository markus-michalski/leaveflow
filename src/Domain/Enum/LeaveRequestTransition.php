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

namespace App\Domain\Enum;

/**
 * Transitions of the `leave_request_approval` workflow. The values are the
 * transition names in config/packages/workflow.php and appear in workflow
 * event names (`workflow.leave_request_approval.transition.<value>`) and in
 * the audit log.
 */
enum LeaveRequestTransition: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case CancelPending = 'cancel_pending';
    case CancelRecorded = 'cancel_recorded';
    case RequestCancel = 'request_cancel';
    case ConfirmCancel = 'confirm_cancel';
    case DenyCancel = 'deny_cancel';
}
