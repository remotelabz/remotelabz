<?php

namespace App\Tests\Security;

use App\Security\ShibbolethAuthenticator;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

class ShibbolethAuthenticatorTest extends TestCase
{
    private function createAuthenticator(bool $enabled = true): ShibbolethAuthenticator
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->with('login')->willReturn('/login');

        $params = $this->createMock(ParameterBagInterface::class);
        $params->method('get')->with('enable_shibboleth')->willReturn($enabled);

        return new ShibbolethAuthenticator(
            $urlGenerator,
            null,
            null,
            $this->createMock(TokenStorageInterface::class),
            null,
            null,
            $this->createMock(JWTTokenManagerInterface::class),
            new NullLogger(),
            $params,
            'example.org',
            null,
            null
        );
    }

    public function testSupportsLoginWithRemoteUser(): void
    {
        $request = Request::create('/login', 'GET', [], [], [], ['REMOTE_USER' => 'user@example.org']);

        $this->assertTrue($this->createAuthenticator()->supports($request));
    }

    public function testSupportsLoginWithRedirectedRemoteUser(): void
    {
        $request = Request::create('/login', 'GET', [], [], [], ['REDIRECT_REMOTE_USER' => 'user@example.org']);

        $this->assertTrue($this->createAuthenticator()->supports($request));
    }

    public function testDoesNotSupportLoginWithOnlySpoofableShibbolethHeader(): void
    {
        $request = Request::create('/login', 'GET', [], [], [], ['HTTP_EPPN' => 'user@example.org']);

        $this->assertFalse($this->createAuthenticator()->supports($request));
    }

    public function testDoesNotSupportLoginWhenShibbolethDisabled(): void
    {
        $request = Request::create('/login', 'GET', [], [], [], ['REMOTE_USER' => 'user@example.org']);

        $this->assertFalse($this->createAuthenticator(false)->supports($request));
    }

    public function testAuthenticateRejectsMissingRemoteUser(): void
    {
        $request = Request::create('/login', 'GET', [], [], [], ['HTTP_EPPN' => 'user@example.org']);

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('Invalid or missing SSO session. Please log in again.');

        $this->createAuthenticator()->authenticate($request);
    }
}
