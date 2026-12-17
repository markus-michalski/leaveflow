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

namespace App\Presentation\Controller\My;

use App\Application\Calendar\BlackoutPeriodViolationException;
use App\Application\Calendar\TeamCapacityQuery;
use App\Application\Leave\BackdatedLeaveRequestException;
use App\Application\Leave\LeaveRequestService;
use App\Application\Leave\MultiDayHalfDayException;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LeaveRequestRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/my/leave-requests', name: 'app_my_leave_request_')]
#[IsGranted('ROLE_USER')]
final class MyLeaveRequestPreviewController extends AbstractOwnLeaveRequestController
{
    public function __construct(
        EmployeeRepository $employeeRepository,
        LeaveRequestRepository $leaveRequestRepository,
        TranslatorInterface $translator,
        private readonly LeaveRequestService $service,
        private readonly TeamCapacityQuery $teamCapacityQuery,
    ) {
        parent::__construct($employeeRepository, $leaveRequestRepository, $translator);
    }

    /**
     * Turbo-Frame endpoint called by the live-preview Stimulus controller
     * whenever start/end/dayType change on the form. Returns a partial that
     * replaces the <turbo-frame id="leave-preview"> block on the new page.
     */
    #[Route('/preview', name: 'preview', methods: ['GET'])]
    public function preview(Request $request): Response
    {
        $employee = $this->getEmployeeOrRedirect();
        if ($employee instanceof Response) {
            return $employee;
        }

        $startRaw = (string) $request->query->get('start_date', '');
        $endRaw = (string) $request->query->get('end_date', '');
        $dayTypeRaw = (string) $request->query->get('day_type', LeaveDayType::FullDay->value);

        $breakdown = null;
        $errorKey = null;
        $peerAbsenceCount = 0;

        $start = $this->parseDate($startRaw);
        $end = $this->parseDate($endRaw);

        if (null === $start || null === $end) {
            $errorKey = 'my.leave_requests.preview.awaiting_dates';
        } elseif ($end < $start) {
            $errorKey = 'my.leave_requests.preview.end_before_start';
        } else {
            $dayType = LeaveDayType::tryFrom($dayTypeRaw) ?? LeaveDayType::FullDay;

            try {
                $breakdown = $this->service->preview($employee, $start, $end, $dayType);
                $peerAbsenceCount = $this->teamCapacityQuery->countOverlappingPeers($employee, $start, $end);
            } catch (BackdatedLeaveRequestException) {
                $errorKey = 'my.leave_requests.preview.backdated';
            } catch (MultiDayHalfDayException) {
                $errorKey = 'my.leave_requests.preview.half_day_multi_day';
            } catch (BlackoutPeriodViolationException) {
                $errorKey = 'my.leave_requests.preview.blackout_period';
            } catch (\ValueError) {
                $errorKey = 'my.leave_requests.preview.unknown_federal_state';
            }
        }

        return $this->render('my/leave_request/_preview.html.twig', [
            'breakdown' => $breakdown,
            'errorKey' => $errorKey,
            'peerAbsenceCount' => $peerAbsenceCount,
        ]);
    }

    private function parseDate(string $raw): ?\DateTimeImmutable
    {
        if ('' === $raw) {
            return null;
        }

        foreach (['d.m.Y', 'Y-m-d'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            if ($parsed instanceof \DateTimeImmutable) {
                return $parsed;
            }
        }

        return null;
    }
}
