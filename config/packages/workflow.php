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

use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\LeaveRequestTransition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'workflows' => [
            'leave_request_approval' => [
                'type' => 'state_machine',
                'audit_trail' => [
                    'enabled' => '%kernel.debug%',
                ],
                'marking_store' => [
                    'type' => 'method',
                    'property' => 'status',
                ],
                'supports' => [LeaveRequest::class],
                'initial_marking' => 'pending',
                'places' => [
                    'pending',
                    'recorded',
                    'approved',
                    'rejected',
                    'cancelled',
                    'cancel_requested',
                ],
                'transitions' => [
                    LeaveRequestTransition::Approve->value => ['from' => 'pending', 'to' => 'approved'],
                    LeaveRequestTransition::Reject->value => ['from' => 'pending', 'to' => 'rejected'],
                    LeaveRequestTransition::CancelPending->value => ['from' => 'pending', 'to' => 'cancelled'],
                    LeaveRequestTransition::CancelRecorded->value => ['from' => 'recorded', 'to' => 'cancelled'],
                    LeaveRequestTransition::RequestCancel->value => ['from' => 'approved', 'to' => 'cancel_requested'],
                    LeaveRequestTransition::ConfirmCancel->value => ['from' => 'cancel_requested', 'to' => 'cancelled'],
                    LeaveRequestTransition::DenyCancel->value => ['from' => 'cancel_requested', 'to' => 'approved'],
                ],
            ],
        ],
    ]);
};
