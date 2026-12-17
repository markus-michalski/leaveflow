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

use App\Application\Admin\CompanySettingsService;
use App\Application\Company\CurrentCompanyResolver;
use App\Domain\Enum\UserRole;
use App\Presentation\Form\CompanyProfileFormType;
use App\Presentation\Upload\CompanyLogoStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/company/settings', name: 'app_admin_company_settings_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminCompanySettingsController extends AbstractController
{
    public function __construct(
        private readonly CurrentCompanyResolver $companies,
        private readonly CompanySettingsService $settings,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly CompanyLogoStorage $logos,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $company = $this->companies->require();
        $form = $this->createForm(CompanyProfileFormType::class, $company);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile|null $logoFile */
            $logoFile = $form->get('logo')->getData();
            if ($logoFile instanceof UploadedFile) {
                try {
                    $newPath = $this->logos->store($logoFile);
                    $this->logos->remove($company->getLogoPath());
                    $company->setLogoPath($newPath);
                } catch (FileException) {
                    $this->addFlash('error', $this->translator->trans('admin.company_settings.flash.logo_upload_failed'));

                    return $this->redirectToRoute('app_admin_company_settings_index');
                }
            }

            $this->settings->save($company);
            $this->addFlash('success', $this->translator->trans('admin.company_settings.flash.profile_saved'));

            return $this->redirectToRoute('app_admin_company_settings_index');
        }

        return $this->render('admin/company_settings/index.html.twig', [
            'company' => $company,
            'today' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTime(0, 0),
            'form' => $form->createView(),
        ]);
    }

    #[Route('/logo', name: 'remove_logo', methods: ['POST'])]
    public function removeLogoAction(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_logo', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $this->logos->remove($company->getLogoPath());
        $company->setLogoPath(null);
        $this->settings->save($company);

        $this->addFlash('success', $this->translator->trans('admin.company_settings.flash.logo_removed'));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }

    #[Route('/2fa-requirement', name: 'set_2fa_requirement', methods: ['POST'])]
    public function set2faRequirement(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_2fa', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $enable = '1' === $request->request->get('enable');

        if (!$enable) {
            $company->disableTwoFactorRequirement();
            $this->settings->save($company);
            $this->addFlash('success', $this->translator->trans('admin.company_settings.flash.2fa_disabled'));

            return $this->redirectToRoute('app_admin_company_settings_index');
        }

        $enforcedFromRaw = trim((string) $request->request->get('enforced_from'));
        if ('' === $enforcedFromRaw) {
            $this->addFlash('error', $this->translator->trans('admin.company_settings.flash.2fa_invalid_date'));

            return $this->redirectToRoute('app_admin_company_settings_index');
        }

        try {
            $enforcedFrom = new \DateTimeImmutable($enforcedFromRaw);
        } catch (\Exception) {
            $this->addFlash('error', $this->translator->trans('admin.company_settings.flash.2fa_invalid_date'));

            return $this->redirectToRoute('app_admin_company_settings_index');
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        try {
            $company->enableTwoFactorRequirement($enforcedFrom, $now);
        } catch (\InvalidArgumentException) {
            $this->addFlash('error', $this->translator->trans('admin.company_settings.flash.2fa_past_date'));

            return $this->redirectToRoute('app_admin_company_settings_index');
        }

        $this->settings->save($company);
        $this->addFlash('success', $this->translator->trans('admin.company_settings.flash.2fa_enabled', [
            '%date%' => $enforcedFrom->format('d.m.Y'),
        ]));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }
}
