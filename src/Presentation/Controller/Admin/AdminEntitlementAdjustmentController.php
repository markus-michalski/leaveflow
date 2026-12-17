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

use App\Application\Company\CurrentCompanyResolver;
use App\Application\Entitlement\EntitlementAdminService;
use App\Application\Input\InputValue;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Entity\User;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LeaveEntitlementAuditEntryRepository;
use App\Presentation\Form\LeaveEntitlementExpiresAtFormType;
use App\Presentation\Form\LeaveEntitlementGrantedHoursFormType;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audited corrections of an existing entitlement: granted hours and the
 * carryover expiry. Every change is written to the entitlement audit trail.
 */
#[Route('/admin/entitlements', name: 'app_admin_entitlement_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEntitlementAdjustmentController extends AbstractController
{
    public function __construct(
        private readonly CurrentCompanyResolver $companies,
        private readonly EmployeeRepository $employeeRepository,
        private readonly LeaveEntitlementAuditEntryRepository $auditRepository,
        private readonly EntitlementAdminService $entitlements,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/{id}/expires', name: 'edit_expiry', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function editExpiry(Request $request, LeaveEntitlement $entry): Response
    {
        // Guard: entitlement must belong to the current company.
        $company = $this->companies->require();
        if ($entry->getEmployee()->getCompany() !== $company) {
            throw $this->createNotFoundException();
        }

        // Guard: only Carryover entries have an expiry — Regular vacation uses
        // the year itself as deadline. Direct URL access on a Regular entry
        // returns 404.
        if (LeaveEntitlementType::Carryover !== $entry->getType()) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(LeaveEntitlementExpiresAtFormType::class, null, [
            'entitlement_year' => $entry->getYear(),
        ]);
        $form->get('expiresAt')->setData($entry->getExpiresAt());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var \DateTimeImmutable|null $expiresAt */
            $expiresAt = $form->get('expiresAt')->getData();
            $reason = trim(InputValue::string($form->get('reason')->getData()));
            $oldExpiry = $entry->getExpiresAt();

            // Same-day no-op: skip mutation and audit. format(Y-m-d) keeps
            // the comparison time-zone-agnostic and tolerant of the form
            // returning a midnight DateTimeImmutable while the entity may
            // already hold one.
            $oldKey = $oldExpiry?->format('Y-m-d');
            $newKey = $expiresAt?->format('Y-m-d');
            if ($oldKey === $newKey) {
                $this->addFlash('success', $this->translator->trans('admin.entitlements.flash.no_change'));

                return $this->redirectToRoute('app_admin_entitlement_index');
            }

            try {
                $this->entitlements->adjustExpiry($entry, $expiresAt, $this->resolveAdminEmployee($company), $reason);
            } catch (OptimisticLockException) {
                $this->addFlash('error', $this->translator->trans('admin.entitlements.flash.conflict'));

                return $this->redirectToRoute('app_admin_entitlement_index');
            } catch (\InvalidArgumentException $e) {
                // Defense in depth: form-level validation should have caught
                // this. Surface as form error if the entity guard still fires.
                $form->get('expiresAt')->addError(new FormError($e->getMessage()));

                return $this->renderWithHistory('admin/entitlements/edit_expiry.html.twig', $form, $entry, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->addFlash('success', $this->translator->trans('admin.entitlements.flash.expiry_updated'));

            return $this->redirectToRoute('app_admin_entitlement_index');
        }

        $status = $form->isSubmitted() && !$form->isValid()
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK;

        return $this->renderWithHistory('admin/entitlements/edit_expiry.html.twig', $form, $entry, $status);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, LeaveEntitlement $entry): Response
    {
        $company = $this->companies->require();
        if ($entry->getEmployee()->getCompany() !== $company) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(LeaveEntitlementGrantedHoursFormType::class);
        $form->get('hoursGranted')->setData($entry->getHoursGranted());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newGrant = InputValue::float($form->get('hoursGranted')->getData());
            $reason = trim(InputValue::string($form->get('reason')->getData()));
            $oldGrant = $entry->getHoursGranted();

            // No-op edit (admin opened the form, didn't change the value):
            // skip both the domain mutation and the audit write — the
            // audit factory enforces "must record an actual change" anyway,
            // catching it here keeps the user-facing flash honest.
            if (abs($oldGrant - $newGrant) < 0.0001) {
                $this->addFlash('success', $this->translator->trans('admin.entitlements.flash.no_change'));

                return $this->redirectToRoute('app_admin_entitlement_index', ['year' => $entry->getYear()]);
            }

            try {
                $this->entitlements->adjustGrantedHours($entry, $newGrant, $this->resolveAdminEmployee($company), $reason);
            } catch (OptimisticLockException) {
                $this->addFlash('error', $this->translator->trans('admin.entitlements.flash.conflict'));

                return $this->redirectToRoute('app_admin_entitlement_index', ['year' => $entry->getYear()]);
            } catch (\InvalidArgumentException|\DomainException $e) {
                $form->get('hoursGranted')->addError(new FormError($e->getMessage()));

                return $this->renderWithHistory('admin/entitlements/edit.html.twig', $form, $entry, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->addFlash('success', $this->translator->trans('admin.entitlements.flash.updated'));

            return $this->redirectToRoute('app_admin_entitlement_index', ['year' => $entry->getYear()]);
        }

        $status = $form->isSubmitted() && !$form->isValid()
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK;

        return $this->renderWithHistory('admin/entitlements/edit.html.twig', $form, $entry, $status);
    }

    private function resolveAdminEmployee(Company $company): ?Employee
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return null;
        }
        $employee = $this->employeeRepository->findOneBy(['user' => $user]);
        if (!$employee instanceof Employee || $employee->getCompany() !== $company) {
            return null;
        }

        return $employee;
    }

    /**
     * @template T
     *
     * @param FormInterface<T> $form
     */
    private function renderWithHistory(string $template, FormInterface $form, LeaveEntitlement $entry, int $status): Response
    {
        return $this->render($template, [
            'form' => $form,
            'entry' => $entry,
            'auditHistory' => $this->auditRepository->findByEntitlement($entry),
        ], new Response('', $status));
    }
}
