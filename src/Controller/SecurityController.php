<?php

declare(strict_types=1);

namespace App\Controller;

use App\Shared\Infrastructure\Security\GitHubCredentials;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

final class SecurityController extends AbstractController
{
    #[Route('/connect/github', name: 'connect_github')]
    public function connect(ClientRegistry $clients): RedirectResponse
    {
        // user:email: league/oauth2-github calls /user/emails when the email is private (404 otherwise).
        // public_repo: fork php/doc-* and open PRs in the reviewer's name (GitHubCredentials).
        return $clients->getClient('github')->redirect(['read:user', 'user:email', GitHubCredentials::PUBLISH_SCOPE], []);
    }

    #[Route('/connect/github/check', name: 'connect_github_check')]
    public function check(): never
    {
        throw new \LogicException('Handled by GitHubAuthenticator.');
    }

    #[Route('/logout', name: 'app_logout')]
    public function logout(): never
    {
        throw new \LogicException('Handled by the firewall logout listener.');
    }
}
