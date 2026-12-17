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

use App\Application\Admin\AbsenceTypeAdminService;
use App\Domain\Entity\AbsenceType;
use App\Domain\Enum\UserRole;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Activate, deactivate and delete an absence type from the list.
 */
#[Route('/admin/absence-types', name: 'app_admin_absence_type_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminAbsenceTypeLifecycleController extends AbstractController
{
    public function __construct(
        private readonly AbsenceTypeAdminService $absenceTypes,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/{id}/toggle', name: 'toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggleActive(Request $request, AbsenceType $entry): Response
    {
        $token = (string) $request->request->get('_token');
        if (!$this->isCsrfTokenValid('toggle-absence-type-'.$entry->getId(), $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($entry->isActive()) {
            $entry->deactivate();
            $flashKey = 'admin.absence_types.flash.deactivated';
        } else {
            $entry->activate();
            $flashKey = 'admin.absence_types.flash.activated';
        }

        $this->absenceTypes->save($entry);
        $this->addFlash('success', $this->translator->trans($flashKey));

        return $this->redirectToRoute('app_admin_absence_type_index');
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, AbsenceType $entry): Response
    {
        $token = (string) $request->request->get('_token');
        if (!$this->isCsrfTokenValid('delete-absence-type-'.$entry->getId(), $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->absenceTypes->delete($entry);

        $this->addFlash('success', $this->translator->trans('admin.absence_types.flash.deleted'));

        return $this->redirectToRoute('app_admin_absence_type_index');
    }
}
