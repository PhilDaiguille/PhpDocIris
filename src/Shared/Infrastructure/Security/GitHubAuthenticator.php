<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use League\OAuth2\Client\Provider\GithubResourceOwner;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class GitHubAuthenticator extends OAuth2Authenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly ClientRegistry $clients,
        private readonly UrlGeneratorInterface $urls,
        private readonly GitHubUserProvider $users,
        private readonly GitHubCredentials $credentials,
    ) {
    }

    public function supports(Request $request): bool
    {
        return 'connect_github_check' === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $client = $this->clients->getClient('github');
        $accessToken = $this->fetchAccessToken($client);
        /** @var GithubResourceOwner $owner */
        $owner = $client->fetchUserFromToken($accessToken);
        $login = (string) $owner->getNickname();

        // Allowlist first (throws for anyone else): never keep a token of a user who can't use the app.
        $this->users->loadUserByIdentifier($login);
        $this->credentials->store($login, $accessToken->getToken(), (string) ($accessToken->getValues()['scope'] ?? ''));

        return new SelfValidatingPassport(new UserBadge($login));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('app_dashboard'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new Response('GitHub authentication failed: '.strtr($exception->getMessageKey(), $exception->getMessageData()), Response::HTTP_FORBIDDEN);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('connect_github'));
    }
}
