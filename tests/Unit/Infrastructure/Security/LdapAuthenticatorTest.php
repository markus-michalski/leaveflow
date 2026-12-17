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

namespace App\Tests\Unit\Infrastructure\Security;

use App\Application\Security\EncryptionServiceInterface;
use App\Application\Security\LdapUserResolver;
use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Repository\CompanyRepository;
use App\Domain\Repository\UserRepository;
use App\Infrastructure\Security\LdapAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

#[CoversClass(LdapAuthenticator::class)]
class LdapAuthenticatorTest extends TestCase
{
    private CompanyRepository&Stub $companyRepo;
    private EncryptionServiceInterface&Stub $encryption;
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->companyRepo = $this->createStub(CompanyRepository::class);
        $this->encryption = $this->createStub(EncryptionServiceInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    #[Test]
    public function throwsAuthenticationExceptionWhenDecryptReturnsNullForStoredPassword(): void
    {
        $encryption = $this->createMock(EncryptionServiceInterface::class);
        $this->encryption = $encryption;
        $logger = $this->createMock(LoggerInterface::class);
        $this->logger = $logger;

        $company = $this->createStub(Company::class);
        $company->method('getLdapHost')->willReturn('ldap.example.com');
        $company->method('getLdapPort')->willReturn(389);
        $company->method('getLdapEncryption')->willReturn('none');
        $company->method('getLdapBindDn')->willReturn('cn=service,dc=example,dc=com');
        $company->method('getLdapBindPassword')->willReturn('some-encrypted-value');

        $this->companyRepo->method('findOneBy')->willReturn($company);
        $encryption->expects($this->once())->method('tryDecrypt')->with('some-encrypted-value')->willReturn(null);

        $logger->expects($this->once())->method('critical');

        $request = Request::create('/login', 'POST', [
            '_username' => 'user@example.com',
            '_password' => 'pw',
            '_csrf_token' => 'csrf-token',
        ]);
        $request->attributes->set('_route', 'app_login');

        $this->expectException(AuthenticationException::class);

        $this->authenticator()->authenticate($request);
    }

    #[Test]
    public function rejectsEmptyPasswordBeforeAnyLdapAccess(): void
    {
        $companyRepo = $this->createMock(CompanyRepository::class);
        $this->companyRepo = $companyRepo;
        $encryption = $this->createMock(EncryptionServiceInterface::class);
        $this->encryption = $encryption;

        $companyRepo->expects($this->never())->method('findOneBy');
        $encryption->expects($this->never())->method('tryDecrypt');

        $request = Request::create('/login', 'POST', [
            '_username' => 'user@example.com',
            '_password' => '',
            '_csrf_token' => 'csrf-token',
        ]);
        $request->attributes->set('_route', 'app_login');

        $this->expectException(BadCredentialsException::class);

        $this->authenticator()->authenticate($request);
    }

    #[Test]
    public function doesNotTrimPasswordWhenCheckingForEmpty(): void
    {
        $companyRepo = $this->createMock(CompanyRepository::class);
        $this->companyRepo = $companyRepo;

        $companyRepo->expects($this->once())->method('findOneBy')->willReturn(null);

        $request = Request::create('/login', 'POST', [
            '_username' => 'user@example.com',
            '_password' => ' ',
            '_csrf_token' => 'csrf-token',
        ]);
        $request->attributes->set('_route', 'app_login');

        $this->expectException(BadCredentialsException::class);

        $this->authenticator()->authenticate($request);
    }

    #[Test]
    public function doesNotLogCriticalWhenNoPasswordStored(): void
    {
        $encryption = $this->createMock(EncryptionServiceInterface::class);
        $this->encryption = $encryption;
        $logger = $this->createMock(LoggerInterface::class);
        $this->logger = $logger;

        $company = $this->createStub(Company::class);
        $company->method('getLdapHost')->willReturn('ldap.example.com');
        $company->method('getLdapPort')->willReturn(389);
        $company->method('getLdapEncryption')->willReturn('none');
        $company->method('getLdapBindDn')->willReturn(null);
        $company->method('getLdapBindPassword')->willReturn(null);

        $this->companyRepo->method('findOneBy')->willReturn($company);
        $encryption->expects($this->never())->method('tryDecrypt');
        $logger->expects($this->never())->method('critical');

        $request = Request::create('/login', 'POST', [
            '_username' => 'user@example.com',
            '_password' => 'pw',
            '_csrf_token' => 'csrf-token',
        ]);

        // ext_ldap is not available in unit tests — any exception here is expected
        try {
            $this->authenticator()->authenticate($request);
        } catch (\Throwable) {
        }
    }

    private function authenticator(): LdapAuthenticator
    {
        $resolver = new LdapUserResolver(
            $this->createStub(UserRepository::class),
            $this->createStub(CompanyRepository::class),
            $this->createStub(UserProvisioningServiceInterface::class),
            $this->createStub(EntityManagerInterface::class),
        );

        return new LdapAuthenticator(
            $this->companyRepo,
            $this->createStub(UserRepository::class),
            $resolver,
            $this->createStub(RouterInterface::class),
            $this->encryption,
            $this->logger,
        );
    }
}
