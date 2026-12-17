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

use App\Application\Approval\ApprovalConflictException;
use App\Application\Company\CurrentCompanyResolver;
use App\Application\Entitlement\EntitlementAdminService;
use App\Application\Entitlement\EntitlementDeletionServiceInterface;
use App\Application\Input\InputValue;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\Repository\LeaveEntitlementRepository;
use App\Presentation\Form\EntitlementProRataHint;
use App\Presentation\Form\LeaveEntitlementFormType;
use App\Presentation\Http\YearQuery;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/entitlements', name: 'app_admin_entitlement_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEntitlementController extends AbstractController
{
    public function __construct(
        private readonly LeaveEntitlementRepository $repository,
        private readonly CurrentCompanyResolver $companies,
        private readonly EmployeeRepository $employeeRepository,
        private readonly EntitlementAdminService $entitlements,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly EntitlementProRataHint $proRataHint,
        private readonly EntitlementDeletionServiceInterface $deletion,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $company = $this->companies->require();

        // Default to the current year so admins of long-running tenants
        // don't have to scroll past years of history every visit. Explicit
        // `?year=all` shows everything; `?year=2026` shows just that year.
        $availableYears = $this->repository->findAvailableYears($company);
        $currentYear = (int) $this->clock->now()->format('Y');

        $selectedYear = YearQuery::fromRequest($request, $currentYear);

        return $this->render('admin/entitlements/index.html.twig', [
            'entries' => $this->repository->findByCompanyAndYear($company, $selectedYear),
            'today' => $this->clock->now()->setTime(0, 0),
            'availableYears' => $availableYears,
            'selectedYear' => $selectedYear,
            'currentYear' => $currentYear,
        ]);
    }

    #[Route('/pro-rata-hint', name: 'pro_rata_hint', methods: ['GET'])]
    public function proRataHintFragment(Request $request): Response
    {
        $company = $this->companies->require();
        $employeeId = $request->query->getInt('employee');
        $year = $request->query->getInt('year');
        $typeRaw = $request->query->getString('type', '');

        $employee = $employeeId > 0
            ? $this->employeeRepository->findOneBy(['id' => $employeeId, 'company' => $company])
            : null;

        $type = '' !== $typeRaw ? LeaveEntitlementType::tryFrom($typeRaw) : null;

        return $this->render('admin/entitlements/_pro_rata_hint.html.twig', [
            'proRataHint' => $this->proRataHint->for($employee, $year, $type),
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $company = $this->companies->require();
        $form = $this->createForm(LeaveEntitlementFormType::class, null, ['company' => $company]);
        // Sensible defaults: current year, Regular type.
        $form->get('year')->setData((int) $this->clock->now()->format('Y'));
        $form->get('type')->setData(LeaveEntitlementType::Regular);
        $form->handleRequest($request);

        $proRataHint = $this->proRataHint->for(
            $form->get('employee')->getData(),
            $form->get('year')->getData(),
            $form->get('type')->getData(),
        );

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var Employee $employee */
            $employee = $form->get('employee')->getData();
            /** @var int $year */
            $year = $form->get('year')->getData();
            /** @var LeaveEntitlementType $type */
            $type = $form->get('type')->getData();
            $hoursGranted = InputValue::float($form->get('hoursGranted')->getData());
            /** @var \DateTimeImmutable|null $expiresAt */
            $expiresAt = $form->get('expiresAt')->getData();

            try {
                $entry = new LeaveEntitlement($employee, $year, $type, $hoursGranted, $expiresAt);
                $this->entitlements->create($entry);
            } catch (UniqueConstraintViolationException|\InvalidArgumentException $e) {
                $form->addError(new FormError($e instanceof UniqueConstraintViolationException
                    ? $this->translator->trans('admin.entitlements.flash.duplicate')
                    : $e->getMessage()));

                return $this->render('admin/entitlements/form.html.twig', [
                    'form' => $form,
                    'proRataHint' => $proRataHint,
                ], new Response('', Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $this->addFlash('success', $this->translator->trans('admin.entitlements.flash.created'));

            return $this->redirectToRoute('app_admin_entitlement_index');
        }

        return $this->render('admin/entitlements/form.html.twig', [
            'form' => $form,
            'proRataHint' => $proRataHint,
        ]);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, LeaveEntitlement $entry): Response
    {
        $company = $this->companies->require();
        if ($entry->getEmployee()->getCompany() !== $company) {
            throw $this->createNotFoundException();
        }

        $token = (string) $request->request->get('_token', '');
        if (!$this->isCsrfTokenValid('entitlement-delete-'.$entry->getId(), $token)) {
            throw $this->createAccessDeniedException();
        }

        $year = $entry->getYear();
        try {
            $hoursUsed = $this->deletion->deleteIfUnused($entry);
        } catch (ApprovalConflictException) {
            $this->addFlash('error', $this->translator->trans('admin.entitlements.flash.conflict'));

            return $this->redirectToRoute('app_admin_entitlement_index', ['year' => $year]);
        }

        if ($hoursUsed > 0) {
            $this->addFlash('error', $this->translator->trans('admin.entitlements.flash.delete_blocked', [
                '%hoursUsed%' => number_format($hoursUsed, 2, ',', '.'),
            ]));

            return $this->redirectToRoute('app_admin_entitlement_index', ['year' => $year]);
        }

        $this->addFlash('success', $this->translator->trans('admin.entitlements.flash.deleted'));

        return $this->redirectToRoute('app_admin_entitlement_index', ['year' => $year]);
    }

    /*
     * Returns pro-rata hint data when an employee joined mid-year and a Regular
     * entitlement is being created for that year. Returns null otherwise so the
     * template can skip the banner entirely.
     *
     * @return array{joinedAt: \DateTimeImmutable, effectiveMonths: int, year: int}|null
     */
    /*
     * Maps the logged-in admin User to its Employee for the audit-trail
     * actor. Returns null for IT-only admin accounts that don't have an
     * HR record — the audit entry's actor is nullable, and the history
     * panel falls back to a generic "Administrator" label in that case.
     */
}
