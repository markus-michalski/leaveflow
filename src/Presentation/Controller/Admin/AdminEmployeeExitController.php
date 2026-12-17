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

namespace App\Presentation\Controller\Admin;

use App\Application\Admin\EmployeeAdminService;
use App\Application\Company\CurrentCompanyResolver;
use App\Domain\Entity\Employee;
use App\Domain\Enum\ExitLeaveHandling;
use App\Domain\Enum\UserRole;
use App\Presentation\Form\EmployeeExitFormType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/employees', name: 'app_admin_employee_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEmployeeExitController extends AbstractController
{
    public function __construct(
        private readonly CurrentCompanyResolver $companies,
        private readonly TranslatorInterface $translator,
        private readonly EmployeeAdminService $employees,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/{id}/exit', name: 'exit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function exit(Request $request, Employee $employee): Response
    {
        $company = $this->companies->require();
        if ($employee->getCompany() !== $company) {
            throw $this->createNotFoundException();
        }

        if (null !== $employee->getLeftAt()) {
            $this->addFlash('warning', $this->translator->trans(
                'admin.employees.flash.already_exited',
                ['%name%' => $employee->getFullName()],
            ));

            return $this->redirectToRoute('app_admin_employee_edit', ['id' => $employee->getId()]);
        }

        $form = $this->createForm(EmployeeExitFormType::class, null, [
            'company_default' => $company->getExitLeaveHandling(),
            'default_exit_date' => $this->clock->now()->setTime(0, 0),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var \DateTimeImmutable $exitDate */
            $exitDate = $form->get('exitDate')->getData();
            /** @var ExitLeaveHandling $handling */
            $handling = $form->get('exitLeaveHandling')->getData();

            try {
                $exitSummary = $this->employees->exit($employee, $exitDate, $handling);

                $this->addFlash('success', $this->translator->trans(
                    'admin.employees.flash.exited',
                    ['%name%' => $employee->getFullName(), '%date%' => $exitSummary->exitDate->format('d.m.Y')],
                ));
                if ($exitSummary->hasRemainingBalance()) {
                    $handlingLabel = $this->translator->trans($exitSummary->exitLeaveHandling->translationKey());
                    $this->addFlash('warning', $this->translator->trans(
                        'admin.employees.flash.exit_remaining_balance',
                        [
                            '%hours%' => number_format($exitSummary->totalRemainingHours, 2, ',', '.'),
                            '%handling%' => $handlingLabel,
                            '%handlingNote%' => $this->exitHandlingNote($exitSummary->exitLeaveHandling),
                        ],
                    ));
                }

                return $this->redirectToRoute('app_admin_employee_index');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/employees/exit.html.twig', [
            'form' => $form,
            'employee' => $employee,
        ]);
    }

    private function exitHandlingNote(ExitLeaveHandling $handling): string
    {
        return match ($handling) {
            ExitLeaveHandling::PayOut => $this->translator->trans('admin.employees.exit_handling_note.pay_out'),
            ExitLeaveHandling::MandatoryConsumption => $this->translator->trans('admin.employees.exit_handling_note.mandatory_consumption'),
            ExitLeaveHandling::Freistellung => $this->translator->trans('admin.employees.exit_handling_note.freistellung'),
        };
    }
}
