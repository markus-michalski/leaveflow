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

use App\Application\Security\EntraUserResolver;
use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\AuthSource;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\CompanyRepository;
use App\Domain\Repository\UserRepository;
use App\Infrastructure\Security\EntraAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use KnpU\OAuth2ClientBundle\Security\Exception\IdentityProviderAuthenticationException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use TheNetworg\OAuth2\Client\Provider\AzureResourceOwner;
use TheNetworg\OAuth2\Client\Token\AccessToken as AzureAccessToken;

#[CoversClass(EntraAuthenticator::class)]
final class EntraAuthenticatorTest extends TestCase
{
    private Company $company;
    private ?User $knownUser = null;

    protected function setUp(): void
    {
        $this->company = new Company('Acme GmbH');
        $this->company->enableEntraOAuth();
    }

    #[Test]
    public function supportsOnlyTheEntraCallbackRoute(): void
    {
        $authenticator = $this->authenticator($this->createStub(OAuth2ClientInterface::class));

        self::assertTrue($authenticator->supports($this->requestForRoute('connect_entra_check')));
        self::assertFalse($authenticator->supports($this->requestForRoute('connect_google_check')));
        self::assertFalse($authenticator->supports($this->requestForRoute('app_login')));
    }

    #[Test]
    public function authenticateLoadsTheUserBehindTheAccessToken(): void
    {
        $this->knownUser = new User($this->company, 'jane@acme.test', UserRole::Employee);

        $client = $this->createMock(OAuth2ClientInterface::class);
        $token = $this->azureToken();
        $client->expects(self::once())->method('getAccessToken')->willReturn($token);
        $client->expects(self::once())->method('fetchUserFromToken')->with($token)->willReturn(new AzureResourceOwner([
            'oid' => 'entra-oid-123',
            'email' => 'jane@acme.test',
        ], $token));

        $passport = $this->authenticator($client)->authenticate($this->requestForRoute('connect_entra_check'));

        self::assertSame($this->knownUser, $passport->getUser());
    }

    #[Test]
    public function aRejectionByTheResolverSurfacesWhenTheUserIsLoaded(): void
    {
        $token = $this->azureToken();
        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('getAccessToken')->willReturn($token);
        $client->method('fetchUserFromToken')->willReturn(new AzureResourceOwner([
            'oid' => 'entra-oid-123',
        ], $token));

        $passport = $this->authenticator($client)->authenticate($this->requestForRoute('connect_entra_check'));

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('entra_no_email');

        $passport->getUser();
    }

    #[Test]
    public function aProviderErrorWhileFetchingTheTokenFailsAuthentication(): void
    {
        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('getAccessToken')->willThrowException(new IdentityProviderException('invalid_grant', 400, []));

        $this->expectException(IdentityProviderAuthenticationException::class);

        $this->authenticator($client)->authenticate($this->requestForRoute('connect_entra_check'));
    }

    #[Test]
    public function successRedirectsToTheDashboard(): void
    {
        $response = $this->authenticator($this->createStub(OAuth2ClientInterface::class))
            ->onAuthenticationSuccess(new Request(), $this->createStub(TokenInterface::class), 'main');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/route/app_dashboard', $response->getTargetUrl());
    }

    #[Test]
    public function failureFlashesTheMessageKeyAndRedirectsToTheLogin(): void
    {
        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $response = $this->authenticator($this->createStub(OAuth2ClientInterface::class))
            ->onAuthenticationFailure($request, new CustomUserMessageAuthenticationException('entra_login_disabled'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/route/app_login', $response->getTargetUrl());
        self::assertSame(['entra_login_disabled'], $session->getFlashBag()->get('error'));
    }

    private function authenticator(OAuth2ClientInterface $client): EntraAuthenticator
    {
        $registry = $this->createStub(ClientRegistry::class);
        $registry->method('getClient')->willReturnCallback(
            static fn (string $key): OAuth2ClientInterface => 'azure' === $key ? $client : throw new \LogicException('Unexpected client '.$key),
        );

        $companies = $this->createStub(CompanyRepository::class);
        $companies->method('findOneBy')->willReturn($this->company);

        $users = $this->createStub(UserRepository::class);
        $users->method('findByIdp')->willReturnCallback(
            fn (AuthSource $source, string $id): ?User => AuthSource::Entra === $source && 'entra-oid-123' === $id ? $this->knownUser : null,
        );

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/route/'.$name);

        return new EntraAuthenticator(
            $registry,
            new EntraUserResolver(
                $users,
                $companies,
                $this->createStub(UserProvisioningServiceInterface::class),
                $this->createStub(EntityManagerInterface::class),
            ),
            $router,
        );
    }

    private function azureToken(): AzureAccessToken
    {
        $token = $this->createStub(AzureAccessToken::class);
        $token->method('getToken')->willReturn('entra-token');

        return $token;
    }

    private function requestForRoute(string $route): Request
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return $request;
    }
}
