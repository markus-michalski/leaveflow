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
use App\Application\Validator\ValidLdapFilter;
use App\Domain\Enum\UserRole;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sign-in options of the company: Google, Microsoft Entra and LDAP. The
 * screen itself is rendered by AdminCompanySettingsController.
 */
#[Route('/admin/company/settings', name: 'app_admin_company_settings_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminCompanySignInController extends AbstractController
{
    public function __construct(
        private readonly CurrentCompanyResolver $companies,
        private readonly CompanySettingsService $settings,
        private readonly TranslatorInterface $translator,
        private readonly ValidatorInterface $validator,
        private readonly EncryptionServiceInterface $encryption,
    ) {
    }

    #[Route('/google-oauth', name: 'set_google_oauth', methods: ['POST'])]
    public function setGoogleOAuth(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_google', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $enable = '1' === $request->request->get('enable');

        if ($enable) {
            $company->enableGoogleOAuth();
        } else {
            $company->disableGoogleOAuth();
        }

        $rawDomain = trim((string) $request->request->get('hosted_domain', ''));
        $company->setGoogleOAuthHostedDomain('' === $rawDomain ? null : $rawDomain);

        $this->settings->save($company);

        $key = $enable
            ? 'admin.company_settings.flash.google_oauth_enabled'
            : 'admin.company_settings.flash.google_oauth_disabled';
        $this->addFlash('success', $this->translator->trans($key));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }

    #[Route('/entra-oauth', name: 'set_entra_oauth', methods: ['POST'])]
    public function setEntraOAuth(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_entra', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $enable = '1' === $request->request->get('enable');

        if ($enable) {
            $company->enableEntraOAuth();
        } else {
            $company->disableEntraOAuth();
        }

        $rawTenantId = trim((string) $request->request->get('tenant_id', ''));
        $company->setEntraOAuthTenantId('' === $rawTenantId ? null : $rawTenantId);

        $this->settings->save($company);

        $key = $enable
            ? 'admin.company_settings.flash.entra_oauth_enabled'
            : 'admin.company_settings.flash.entra_oauth_disabled';
        $this->addFlash('success', $this->translator->trans($key));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }

    #[Route('/ldap', name: 'set_ldap', methods: ['POST'])]
    public function setLdap(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('company_settings_ldap', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $company = $this->companies->require();
        $enable = '1' === $request->request->get('enable');

        // Read all inputs before touching the entity
        $host = trim((string) $request->request->get('ldap_host', '')) ?: null;
        $port = (int) $request->request->get('ldap_port', 389);
        $encryption = trim((string) $request->request->get('ldap_encryption', 'none')) ?: null;
        $bindDn = trim((string) $request->request->get('ldap_bind_dn', '')) ?: null;
        $rawPassword = (string) $request->request->get('ldap_bind_password', '');
        $baseDn = trim((string) $request->request->get('ldap_base_dn', '')) ?: null;
        $rawFilter = trim((string) $request->request->get('ldap_user_filter', '')) ?: null;
        $groupManagerDn = trim((string) $request->request->get('ldap_group_manager_dn', '')) ?: null;
        $groupAdminDn = trim((string) $request->request->get('ldap_group_admin_dn', '')) ?: null;

        // Validate before mutating; skip when disabling LDAP so a stored invalid filter never blocks the disable action
        if ($enable && null !== $rawFilter) {
            $violations = $this->validator->validate($rawFilter, new ValidLdapFilter());
            if (\count($violations) > 0) {
                foreach ($violations as $violation) {
                    $this->addFlash('error', $this->translator->trans((string) $violation->getMessage()));
                }

                return $this->redirectToRoute('app_admin_company_settings_index');
            }
        }

        if ($enable) {
            $company->enableLdap();
        } else {
            $company->disableLdap();
        }
        $company->setLdapHost($host);
        $company->setLdapPort($port > 0 ? $port : null);
        $company->setLdapEncryption($encryption);
        $company->setLdapBindDn($bindDn);
        if ('' !== $rawPassword) {
            $company->setLdapBindPassword($this->encryption->encrypt($rawPassword));
        }
        $company->setLdapBaseDn($baseDn);
        $company->setLdapUserFilter($rawFilter);
        $company->setLdapGroupManagerDn($groupManagerDn);
        $company->setLdapGroupAdminDn($groupAdminDn);

        $this->settings->save($company);

        $key = $enable
            ? 'admin.company_settings.flash.ldap_enabled'
            : 'admin.company_settings.flash.ldap_disabled';
        $this->addFlash('success', $this->translator->trans($key));

        return $this->redirectToRoute('app_admin_company_settings_index');
    }
}
