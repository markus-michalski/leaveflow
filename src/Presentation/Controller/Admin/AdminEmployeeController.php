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
use App\Application\Input\InputValue;
use App\Domain\Entity\Employee;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\EmployeeRepository;
use App\Presentation\Form\EmployeeFormMapper;
use App\Presentation\Form\EmployeeType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Employee list, create and edit. Exit, request history and CSV export live
 * in their own controllers under the same route prefix.
 */
#[Route('/admin/employees', name: 'app_admin_employee_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEmployeeController extends AbstractController
{
    public function __construct(
        private readonly EmployeeRepository $employeeRepository,
        private readonly CurrentCompanyResolver $companies,
        private readonly TranslatorInterface $translator,
        private readonly EmployeeAdminService $employees,
        private readonly EmployeeFormMapper $formMapper,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $company = $this->companies->require();
        $today = $this->clock->now();
        $filter = $request->query->getString('filter', 'active');
        if (!\in_array($filter, ['active', 'inactive', 'all'], true)) {
            $filter = 'active';
        }

        return $this->render('admin/employees/index.html.twig', [
            'employees' => $this->employeeRepository->findByCompanyAndStatus($company, $filter, $today),
            'filter' => $filter,
            'today' => $today,
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $company = $this->companies->require();

        $form = $this->createForm(EmployeeType::class, null, [
            'company' => $company,
            'is_edit' => false,
        ]);
        // Auto is the default for fresh creates — admins flip to manual
        // explicitly when they need an uneven distribution.
        $form->get('distributionMode')->setData(EmployeeType::MODE_AUTO);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $employeeNumber = trim(InputValue::string($form->get('employeeNumber')->getData()));

            if (null !== $this->employeeRepository->findOneByEmployeeNumber($company, $employeeNumber)) {
                $form->get('employeeNumber')->addError(new FormError(
                    $this->translator->trans('admin.employees.error.duplicate_number', ['%number%' => $employeeNumber]),
                ));
            } else {
                try {
                    $employee = $this->formMapper->createEmployee($form, $company, $employeeNumber);
                    $this->employees->create($employee);

                    $this->addFlash('success', $this->translator->trans(
                        'admin.employees.flash.created',
                        ['%name%' => $employee->getFullName()],
                    ));

                    return $this->redirectToRoute('app_admin_employee_index');
                } catch (\InvalidArgumentException $e) {
                    $form->addError(new FormError($e->getMessage()));
                }
            }
        }

        return $this->render('admin/employees/form.html.twig', [
            'form' => $form,
            'is_new' => true,
            'proRataHint' => null,
        ]);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, Employee $employee): Response
    {
        $company = $this->companies->require();
        if ($employee->getCompany() !== $company) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(EmployeeType::class, null, [
            'company' => $company,
            'is_edit' => true,
            'current_employee' => $employee,
        ]);
        $this->formMapper->prefill($form, $employee);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newNumber = trim(InputValue::string($form->get('employeeNumber')->getData()));
            $collision = $this->employeeRepository->findOneByEmployeeNumber($company, $newNumber);

            if (null !== $collision && $collision !== $employee) {
                $form->get('employeeNumber')->addError(new FormError(
                    $this->translator->trans('admin.employees.error.duplicate_number', ['%number%' => $newNumber]),
                ));
            } else {
                try {
                    $this->formMapper->applyToEmployee($form, $employee);
                    $this->employees->save($employee);

                    $this->addFlash('success', $this->translator->trans(
                        'admin.employees.flash.updated',
                        ['%name%' => $employee->getFullName()],
                    ));

                    return $this->redirectToRoute('app_admin_employee_index');
                } catch (\InvalidArgumentException $e) {
                    $form->addError(new FormError($e->getMessage()));
                }
            }
        }

        return $this->render('admin/employees/form.html.twig', [
            'form' => $form,
            'is_new' => false,
            'employee' => $employee,
            'proRataHint' => $this->formMapper->proRataHint($employee),
        ]);
    }
}
