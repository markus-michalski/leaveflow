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
use App\Application\Security\EncryptionServiceInterface;
use App\Domain\Enum\UserRole;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Teams and Slack notifications of the company. The screen itself is
 * rendered by AdminCompanySettingsController.
 */
#[Route('/admin/company/settings', name: 'app_admin_company_settings_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminCompanyMessagingController extends AbstractController
{
    public function __construct(
        private readonly CurrentCompanyResolver $companies,
        private readonly CompanySettingsService $settings,
        private readonly TranslatorInterface $translator,
        private readonly EncryptionServiceInterface $encryption,
    ) {
    }

    #[Route('/teams', name: 'set_teams', methods: ['POST'])]
    public function setTeams(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_teams', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $enable = '1' === $request->request->get('enable');

        if ($enable) {
            $rawUrl = trim((string) $request->request->get('teams_webhook_url', ''));
            if ('' !== $rawUrl) {
                try {
                    $company->setTeamsWebhookUrl($rawUrl);
                } catch (\InvalidArgumentException) {
                    $this->addFlash('error', $this->translator->trans('admin.company_settings.flash.teams_invalid_url'));

                    return $this->redirectToRoute('app_admin_company_settings_index');
                }
            }
            $company->enableTeams();
        } else {
            $company->disableTeams();
        }

        $this->settings->save($company);

        $key = $enable
            ? 'admin.company_settings.flash.teams_enabled'
            : 'admin.company_settings.flash.teams_disabled';
        $this->addFlash('success', $this->translator->trans($key));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }

    #[Route('/slack', name: 'set_slack', methods: ['POST'])]
    public function setSlack(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_slack', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $enable = '1' === $request->request->get('enable');

        if ($enable) {
            $rawToken = (string) $request->request->get('slack_bot_token', '');
            $rawSecret = (string) $request->request->get('slack_signing_secret', '');
            $channelId = trim((string) $request->request->get('slack_channel_id', ''));

            if ('' !== $rawToken) {
                $company->setSlackBotToken($this->encryption->encrypt($rawToken));
            }
            if ('' !== $rawSecret) {
                $company->setSlackSigningSecret($this->encryption->encrypt($rawSecret));
            }
            $company->setSlackChannelId('' !== $channelId ? $channelId : null);
            $company->enableSlack();
        } else {
            $company->disableSlack();
        }

        $this->settings->save($company);

        $key = $enable
            ? 'admin.company_settings.flash.slack_enabled'
            : 'admin.company_settings.flash.slack_disabled';
        $this->addFlash('success', $this->translator->trans($key));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }
}
