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
use App\Application\Leave\BackdatedLeaveRequestException;
use App\Application\Leave\InsufficientLeaveBalanceException;
use App\Application\Leave\LeaveRequestService;
use App\Application\Leave\MultiDayHalfDayException;
use App\Application\Leave\NoEntitlementForYearException;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\LeaveRequestStatus;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LeaveRequestAuditEntryRepository;
use App\Domain\Repository\LeaveRequestRepository;
use App\Presentation\Form\LeaveRequestFormType;
use App\Presentation\Http\YearQuery;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/my/leave-requests', name: 'app_my_leave_request_')]
#[IsGranted('ROLE_USER')]
final class MyLeaveRequestController extends AbstractOwnLeaveRequestController
{
    public function __construct(
        EmployeeRepository $employeeRepository,
        LeaveRequestRepository $leaveRequestRepository,
        TranslatorInterface $translator,
        private readonly LeaveRequestAuditEntryRepository $auditRepository,
        private readonly LeaveRequestService $service,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($employeeRepository, $leaveRequestRepository, $translator);
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $employee = $this->getEmployeeOrRedirect();
        if ($employee instanceof Response) {
            return $employee;
        }

        // Default to current year so the list stays scannable on long-tenured
        // employees. ?year=N pins a specific year, ?year=all shows everything,
        // garbage falls back to the current-year default.
        $allRequests = $this->leaveRequestRepository->findAllByEmployee($employee, null);
        $availableYears = [];
        foreach ($allRequests as $req) {
            $availableYears[(int) $req->getStartDate()->format('Y')] = true;
        }
        $availableYears = array_keys($availableYears);
        rsort($availableYears);

        $currentYear = (int) $this->clock->now()->format('Y');
        $selectedYear = YearQuery::fromRequest($request, $currentYear);

        $filteredRequests = null === $selectedYear
            ? $allRequests
            : $this->leaveRequestRepository->findAllByEmployee($employee, $selectedYear);

        return $this->render('my/leave_request/index.html.twig', [
            'employee' => $employee,
            'requests' => $filteredRequests,
            'availableYears' => $availableYears,
            'selectedYear' => $selectedYear,
            'currentYear' => $currentYear,
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $employee = $this->getEmployeeOrRedirect();
        if ($employee instanceof Response) {
            return $employee;
        }

        $form = $this->createForm(LeaveRequestFormType::class, null, [
            'company' => $employee->getCompany(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var \DateTimeImmutable $start */
            $start = $form->get('startDate')->getData();
            /** @var \DateTimeImmutable $end */
            $end = $form->get('endDate')->getData();
            /** @var LeaveDayType $dayType */
            $dayType = $form->get('dayType')->getData();
            /** @var AbsenceType $absenceType */
            $absenceType = $form->get('absenceType')->getData();

            if ($end < $start) {
                $form->get('endDate')->addError(new FormError(
                    $this->translator->trans('my.leave_requests.error.end_before_start'),
                ));
            } elseif ($absenceType->getCompany() !== $employee->getCompany()) {
                $form->get('absenceType')->addError(new FormError(
                    $this->translator->trans('my.leave_requests.error.absence_type_foreign'),
                ));
            } else {
                try {
                    $leaveRequest = $this->service->create($employee, $absenceType, $start, $end, $dayType);
                    $this->addFlash('success', $this->translator->trans(
                        'my.leave_requests.flash.created',
                        ['%hours%' => number_format($leaveRequest->getTotalHours(), 2, ',', '.')],
                    ));

                    return $this->redirectToRoute('app_my_leave_request_index');
                } catch (BackdatedLeaveRequestException) {
                    $form->get('startDate')->addError(new FormError(
                        $this->translator->trans('my.leave_requests.error.backdated'),
                    ));
                } catch (MultiDayHalfDayException) {
                    $form->get('dayType')->addError(new FormError(
                        $this->translator->trans('my.leave_requests.error.half_day_multi_day'),
                    ));
                } catch (BlackoutPeriodViolationException $e) {
                    $reasons = array_map(
                        static fn ($period) => $period->getReason(),
                        $e->blackoutPeriods,
                    );
                    $form->get('startDate')->addError(new FormError(
                        $this->translator->trans('my.leave_requests.error.blackout_period', [
                            '%reasons%' => implode(', ', $reasons),
                        ]),
                    ));
                } catch (NoEntitlementForYearException $e) {
                    $form->addError(new FormError(
                        $this->translator->trans('my.leave_requests.error.no_entitlement_for_year', [
                            '%year%' => (string) $e->year,
                        ]),
                    ));
                } catch (InsufficientLeaveBalanceException $e) {
                    $form->addError(new FormError(
                        $this->translator->trans('my.leave_requests.error.insufficient_balance', [
                            '%year%' => (string) $e->year,
                            '%requested%' => number_format($e->requestedHours, 2, ',', '.'),
                            '%available%' => number_format($e->availableHours, 2, ',', '.'),
                        ]),
                    ));
                }
            }
        }

        return $this->render('my/leave_request/new.html.twig', [
            'form' => $form,
            'employee' => $employee,
            'isInProbation' => $employee->isInProbation($this->clock->now()),
        ]);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $employee = $this->getEmployeeOrRedirect();
        if ($employee instanceof Response) {
            return $employee;
        }

        $leaveRequest = $this->findOwnRequest($id, $employee);

        return $this->render('my/leave_request/show.html.twig', [
            'leaveRequest' => $leaveRequest,
            'canRequestCancel' => $this->canRequestCancel($leaveRequest),
            'auditEntries' => $this->auditRepository->findByLeaveRequest($leaveRequest),
        ]);
    }

    private function canRequestCancel(LeaveRequest $leaveRequest): bool
    {
        if (LeaveRequestStatus::Approved !== $leaveRequest->getStatus()) {
            return false;
        }

        return $leaveRequest->getStartDate() > $this->clock->now()->setTime(0, 0);
    }
}
