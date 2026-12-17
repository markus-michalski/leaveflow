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

use App\Application\Security\GoogleUserResolver;
use App\Application\Security\UserProvisioningServiceInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\AuthSource;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\CompanyRepository;
use App\Domain\Repository\UserRepository;
use App\Infrastructure\Security\GoogleAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use KnpU\OAuth2ClientBundle\Security\Exception\IdentityProviderAuthenticationException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Token\AccessToken;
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

#[CoversClass(GoogleAuthenticator::class)]
final class GoogleAuthenticatorTest extends TestCase
{
    private Company $company;
    private ?User $knownUser = null;

    protected function setUp(): void
    {
        $this->company = new Company('Acme GmbH');
        $this->company->enableGoogleOAuth();
    }

    #[Test]
    public function supportsOnlyTheGoogleCallbackRoute(): void
    {
        $authenticator = $this->authenticator($this->createStub(OAuth2ClientInterface::class));

        self::assertTrue($authenticator->supports($this->requestForRoute('connect_google_check')));
        self::assertFalse($authenticator->supports($this->requestForRoute('connect_entra_check')));
        self::assertFalse($authenticator->supports($this->requestForRoute('app_login')));
    }

    #[Test]
    public function authenticateLoadsTheUserBehindTheAccessToken(): void
    {
        $this->knownUser = new User($this->company, 'jane@acme.test', UserRole::Employee);

        $client = $this->createMock(OAuth2ClientInterface::class);
        $token = new AccessToken(['access_token' => 'google-token']);
        $client->expects(self::once())->method('getAccessToken')->willReturn($token);
        $client->expects(self::once())->method('fetchUserFromToken')->with($token)->willReturn(new GoogleUser([
            'sub' => 'google-123',
            'email' => 'jane@acme.test',
            'email_verified' => true,
        ]));

        $passport = $this->authenticator($client)->authenticate($this->requestForRoute('connect_google_check'));

        self::assertSame($this->knownUser, $passport->getUser());
    }

    #[Test]
    public function aRejectionByTheResolverSurfacesWhenTheUserIsLoaded(): void
    {
        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'google-token']));
        $client->method('fetchUserFromToken')->willReturn(new GoogleUser([
            'sub' => 'google-123',
            'email' => 'jane@acme.test',
            'email_verified' => false,
        ]));

        $passport = $this->authenticator($client)->authenticate($this->requestForRoute('connect_google_check'));

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('google_email_not_verified');

        $passport->getUser();
    }

    #[Test]
    public function aProviderErrorWhileFetchingTheTokenFailsAuthentication(): void
    {
        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('getAccessToken')->willThrowException(new IdentityProviderException('invalid_grant', 400, []));

        $this->expectException(IdentityProviderAuthenticationException::class);

        $this->authenticator($client)->authenticate($this->requestForRoute('connect_google_check'));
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
            ->onAuthenticationFailure($request, new CustomUserMessageAuthenticationException('google_login_disabled'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/route/app_login', $response->getTargetUrl());
        self::assertSame(['google_login_disabled'], $session->getFlashBag()->get('error'));
    }

    private function authenticator(OAuth2ClientInterface $client): GoogleAuthenticator
    {
        $registry = $this->createStub(ClientRegistry::class);
        $registry->method('getClient')->willReturnCallback(
            static fn (string $key): OAuth2ClientInterface => 'google' === $key ? $client : throw new \LogicException('Unexpected client '.$key),
        );

        $companies = $this->createStub(CompanyRepository::class);
        $companies->method('findOneBy')->willReturn($this->company);

        $users = $this->createStub(UserRepository::class);
        $users->method('findByIdp')->willReturnCallback(
            fn (AuthSource $source, string $id): ?User => AuthSource::Google === $source && 'google-123' === $id ? $this->knownUser : null,
        );

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/route/'.$name);

        return new GoogleAuthenticator(
            $registry,
            new GoogleUserResolver(
                $users,
                $companies,
                $this->createStub(UserProvisioningServiceInterface::class),
                $this->createStub(EntityManagerInterface::class),
            ),
            $router,
        );
    }

    private function requestForRoute(string $route): Request
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return $request;
    }
}
