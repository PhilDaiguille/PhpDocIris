<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Repository\Domain\Entity\Project;
use App\Shared\Infrastructure\Security\User;
use App\Synchronization\Application\Command\ImportIssues;
use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\TranslationRun;
use App\Twig\Components\IssueUpdatePanel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class UiTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnonymousUsersAreSentToGitHubLogin(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/connect/github');
    }

    public function testLoginAsksGitHubForThePublishScope(): void
    {
        $this->client->request('GET', '/connect/github');

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://github.com/login/oauth/authorize', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('read:user,user:email,public_repo', $query['scope']);
    }

    public function testDashboardShowsCountersAndRecentIssues(): void
    {
        $this->createIssue();
        $this->client->loginUser(new User('octocat', admin: true));

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Tableau de bord');
        self::assertAnySelectorTextContains('td', '#1657');
        // No real network in tests: revcheck is unreachable, the page still renders and says so.
        self::assertAnySelectorTextContains('h2', 'Où en est php/doc-es');
        self::assertAnySelectorTextContains('p', 'résumé indisponible');
        self::assertSelectorExists('img[src="https://doc.php.net/img-status-all.php"][alt]');
    }

    public function testHistoryListsRunsAndFailedJobsThatCanBeDropped(): void
    {
        $issue = $this->createIssue();
        $run = new TranslationRun($issue, 'symfony_ai', 'qwen3:1.7b');
        $run->fail('1 fichier(s) en échec');

        $this->em->persist($run);
        $this->em->flush();
        self::getContainer()->get('messenger.transport.failed')->send(new Envelope(
            new ImportIssues((int) $issue->getProject()->getId()),
            [ErrorDetailsStamp::create(new \RuntimeException('API rate limit exceeded')), new RedeliveryStamp(0)], // what Messenger adds on failure
        ));
        $this->client->loginUser(new User('octocat', admin: true));

        $crawler = $this->client->request('GET', '/runs');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('td', 'qwen3:1.7b');
        self::assertAnySelectorTextContains('td', '1 fichier(s) en échec');
        self::assertAnySelectorTextContains('td', 'API rate limit exceeded');
        self::assertAnySelectorTextContains('td', date('d/m/Y'));

        $this->client->submit($crawler->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Aucune tâche en échec');
    }

    public function testNoCssIsImportedFromJsBecauseTheCspBlocksTheDataModulesThatWouldKillAllScripts(): void
    {
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/');

        self::assertStringNotContainsString('data:application/javascript', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('link[rel="stylesheet"][href*="/styles/app"]');
        self::assertSelectorExists('link[rel="stylesheet"][href*="live.min"]');
        self::assertSelectorNotExists('script:not([src]):not([data-turbo-eval="false"])', 'Turbo would re-run inline scripts with a new nonce: CSP violation');
    }

    public function testAutonomousModeIsToggledPerProject(): void
    {
        $project = $this->createIssue()->getProject();
        $this->client->loginUser(new User('octocat', admin: true));

        $crawler = $this->client->request('GET', '/projects');
        $this->client->submit($crawler->selectButton('Mode autonome : désactivé')->form());
        $this->client->followRedirect();

        self::assertSelectorExists('button[aria-pressed="true"]');
        self::assertTrue($this->em->find(Project::class, $project->getId())->isAutoGenerate());
    }

    public function testIssuePageListsFilesAndAppliesReviewTransitions(): void
    {
        $issue = $this->createIssue();
        foreach (['analyze', 'translate', 'request_review'] as $t) {
            self::getContainer()->get('state_machine.synchronization_issue')->apply($issue, $t);
        }
        $this->em->flush();
        $this->client->loginUser(new User('octocat', admin: true));

        $crawler = $this->client->request('GET', '/issues/'.$issue->getId());
        self::assertAnySelectorTextContains('td', 'reference/strings/functions/strlen.xml');

        $this->client->submit($crawler->selectButton('Valider la proposition')->form());
        self::assertResponseRedirects('/issues/'.$issue->getId());
        $this->em->clear();
        self::assertSame('approved', $this->em->find(SynchronizationIssue::class, $issue->getId())->getStatus());
    }

    public function testReviewPageListsOnlyIssuesWaitingForADecision(): void
    {
        $waiting = $this->createIssue();
        foreach (['analyze', 'translate', 'request_review'] as $t) {
            self::getContainer()->get('state_machine.synchronization_issue')->apply($waiting, $t);
        }
        $this->em->flush();
        $this->client->loginUser(new User('octocat', admin: true));

        $this->client->request('GET', '/review');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/issues/'.$waiting->getId().'"]');
        self::assertSelectorCount(1, 'tbody tr');
    }

    public function testReviewPageSaysWhenThereIsNothingToReview(): void
    {
        $this->createIssue(); // detected, not waiting for review
        $this->client->loginUser(new User('octocat', admin: true));

        $this->client->request('GET', '/review');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Rien à relire');
    }

    public function testAProjectCanBeAddedFromAGitHubIssuesLink(): void
    {
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/projects');

        $this->client->submitForm('Ajouter', [
            'new_project[targetRepository]' => 'https://github.com/php/doc-fr/issues',
            'new_project[targetLanguage]' => 'fr',
        ]);

        self::assertResponseRedirects('/projects');
        $project = $this->em->getRepository(Project::class)->findOneBy(['targetRepository' => 'php/doc-fr']);
        self::assertNotNull($project);
        self::assertSame('php/doc-en', $project->getSourceRepository());
        self::assertSame('sync-en', $project->getIssueLabel());

        $this->client->followRedirect();
        self::assertSelectorExists('button:contains("Importer les issues")');
    }

    public function testGlossaryTermsCanBeAddedOnceAndRemoved(): void
    {
        $project = $this->createIssue()->getProject();
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/projects/'.$project->getId().'/glossary');

        $this->client->submitForm('Ajouter', ['glossary_entry[term]' => ' callback ', 'glossary_entry[translation]' => 'retrollamada']);
        self::assertResponseRedirects('/projects/'.$project->getId().'/glossary');
        $glossary = self::getContainer()->get(\App\Translation\Domain\Repository\GlossaryRepositoryInterface::class);
        self::assertSame(['callback' => 'retrollamada'], $glossary->glossaryFor($project, new \App\Translation\Domain\ValueObject\LanguageCode('es')), 'Sent to the model from now on.');

        $this->client->followRedirect();
        $this->client->submitForm('Ajouter', ['glossary_entry[term]' => 'callback', 'glossary_entry[translation]' => 'otra']);
        self::assertSelectorTextContains('body', 'Ce terme est déjà dans le glossaire.');

        $this->client->submitForm('Retirer');
        self::assertResponseRedirects();
        self::assertSame([], $glossary->glossaryFor($project, new \App\Translation\Domain\ValueObject\LanguageCode('es')));
    }

    public function testGlossaryFollowsTheTargetRepoGuideButSiteEntriesWin(): void
    {
        $project = $this->createIssue()->getProject();
        $guide = "| `callback` | retrollamada |\n* ❌ `preveer` &rarr; la forma correcta es \"prever\"\n";
        $this->client->disableReboot(); // keep the fake GitHub across requests
        self::getContainer()->set('github.client', new MockHttpClient(static function (string $method, string $url) use (&$guide): MockResponse {
            return str_ends_with($url, '/diccionario.md') ? new MockResponse($guide) : new MockResponse('', ['http_code' => 404]);
        }));
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/projects/'.$project->getId().'/glossary');

        $this->client->submitForm('Synchroniser avec le dépôt');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '2 changement(s) depuis le dépôt');
        self::assertSelectorNotExists('button[aria-label="Retirer callback"]'); // synced: changed in the repo, not here

        foreach ([['forbidden', 'librería', 'biblioteca'], ['term', 'path', 'camino']] as [$kind, $term, $translation]) {
            $this->client->submitForm('Ajouter', ['glossary_entry[kind]' => $kind, 'glossary_entry[term]' => $term, 'glossary_entry[translation]' => $translation]);
            $this->client->followRedirect();
        }

        // The repo changes: one term reworded, one error dropped, one term clashing with a site entry.
        $guide = "| `callback` | devolución de llamada |\n| `path` | ruta de acceso |\n";
        $style = self::getContainer()->get(\App\Translation\Application\Service\StyleGuide::class);
        self::assertSame(2, $style->sync($project));

        $glossary = self::getContainer()->get(\App\Translation\Domain\Repository\GlossaryRepositoryInterface::class);
        $es = new \App\Translation\Domain\ValueObject\LanguageCode('es');
        self::assertSame(['callback' => 'devolución de llamada', 'path' => 'camino'], $glossary->glossaryFor($project, $es));
        self::assertSame(['librería' => 'biblioteca'], $glossary->forbiddenFor($project, $es));
        self::assertSame(['Ligne 1 : « librería » → « biblioteca » (trouvé : « Librería »)'], $style->errors($project, 'a.xml', '<para>Librería</para>'));

        $this->client->request('GET', '/projects/'.$project->getId().'/glossary');
        $this->client->submitForm('Synchroniser avec le dépôt');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Déjà à jour');
    }

    public function testIssuesClosedOnGitHubAreHiddenFromTheList(): void
    {
        $issue = $this->createIssue();
        $issue->markOpen(false);

        $this->em->flush();
        $this->client->loginUser(new User('octocat', admin: true));

        $this->client->request('GET', '/issues');
        self::assertSelectorNotExists('a[href="/issues/'.$issue->getId().'"]');

        $this->client->request('GET', '/issues/'.$issue->getId());
        self::assertSelectorTextContains('h1', 'Fermée sur GitHub');
    }

    public function testMergedIssuesAreFiledUnderDone(): void
    {
        $issue = $this->createIssue();
        $issue->setStatus('merged');

        $this->em->flush();
        $this->client->loginUser(new User('octocat', admin: true));

        $crawler = $this->client->request('GET', '/issues');
        self::assertSelectorNotExists('a[href="/issues/'.$issue->getId().'"]');
        self::assertSelectorTextContains('body', 'Aucune issue en cours');

        $this->client->click($crawler->selectLink('Terminées (1)')->link());
        self::assertSelectorTextContains('h1', 'Issues terminées');
        self::assertSelectorExists('a[href="/issues/'.$issue->getId().'"]');

        $this->client->request('GET', '/');
        self::assertSelectorNotExists('a[href="/issues/'.$issue->getId().'"]');
    }

    public function testPagesSendSecurityHeadersAndTheImportmapCarriesTheCspNonce(): void
    {
        $this->client->loginUser(new User('octocat', admin: true));
        $crawler = $this->client->request('GET', '/review');

        $headers = $this->client->getResponse()->headers;
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $csp = (string) $headers->get('Content-Security-Policy');
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringNotContainsString('unsafe-inline', explode('style-src', $csp)[0], 'No inline script without nonce');
        self::assertMatchesRegularExpression("/script-src[^;]*'nonce-([^']+)'/", $csp);
        preg_match("/'nonce-([^']+)'/", $csp, $m);
        self::assertSame($m[1], $crawler->filter('script[type="importmap"]')->attr('nonce'), 'The importmap runs under the CSP');
    }

    public function testLogoutNeedsTheCsrfTokenOfTheLink(): void
    {
        $this->client->loginUser(new User('octocat', admin: true));
        $crawler = $this->client->request('GET', '/review');
        $logout = $crawler->selectLink('Déconnexion')->link()->getUri();
        self::assertStringContainsString('_csrf_token=', $logout);

        $this->client->request('GET', '/logout'); // a forged link, e.g. <img src="/logout"> on another site
        $this->client->request('GET', '/review');
        self::assertResponseIsSuccessful('Still logged in');
    }

    public function testOnlyAdminsManageProjectsGlossaryAutonomousModeAndFailedJobs(): void
    {
        $project = $this->createIssue()->getProject();
        $this->client->loginUser(new User('reviewer'));

        $this->client->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[name="new_project"]');
        self::assertSelectorNotExists('button[aria-pressed]');
        self::assertSelectorExists('form[action$="/import"]', 'Everyone can still sync');

        $this->client->request('GET', '/projects/'.$project->getId().'/glossary');
        self::assertSelectorNotExists('form[name="glossary_entry"]');

        foreach (['/projects/'.$project->getId().'/auto', '/runs/failed/1/delete'] as $url) {
            $this->client->request('POST', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $this->client->request('POST', '/projects', ['new_project' => ['targetRepository' => 'php/doc-fr', 'targetLanguage' => 'fr']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->em->getRepository(Project::class)->count([]));
    }

    public function testAdminsComeFromTheirOwnListAndCanLogInWithoutBeingAllowedTwice(): void
    {
        $provider = new \App\Shared\Infrastructure\Security\GitHubUserProvider(['reviewer'], [' OctoCat ']);

        self::assertContains('ROLE_ADMIN', $provider->loadUserByIdentifier('octocat')->getRoles());
        self::assertSame(['ROLE_USER'], $provider->loadUserByIdentifier('reviewer')->getRoles());
        $this->expectException(\Symfony\Component\Security\Core\Exception\UserNotFoundException::class);
        $provider->loadUserByIdentifier('stranger');
    }

    public function testRevcheckListsLoadInALazyFrameSoTheProjectsPageNeverWaitsForDocPhpNet(): void
    {
        $project = $this->createIssue()->getProject();
        $this->client->loginUser(new User('octocat', admin: true));

        $this->client->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('turbo-frame#revcheck-%d[loading="lazy"][src="/projects/%d/revcheck"]', $project->getId(), $project->getId()));

        // No real network in tests: revcheck is unreachable, the frame still renders and says so.
        $this->client->request('GET', '/projects/'.$project->getId().'/revcheck');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#revcheck-'.$project->getId());
        self::assertAnySelectorTextContains('li', 'Aucun fichier (ou revcheck injoignable)');
    }

    public function testTheIssuePanelFollowsTheWorkerOnEachPoll(): void
    {
        $issue = $this->createIssue();
        $proposal = new FileTranslationProposal($issue->getFileChanges()->first());
        $this->em->persist($proposal);
        $this->em->flush();

        $panel = $this->createLiveComponent(IssueUpdatePanel::class, ['issue' => $issue], $this->client)->actingAs(new User('octocat', admin: true));
        $html = (string) $panel->render();
        self::assertStringContainsString('data-poll', $html, 'Busy: the panel polls.');
        self::assertStringContainsString("En file d'attente (n° 1)", $html);
        self::assertStringContainsString('Fichiers traités : 0/1', $html);
        self::assertStringContainsString('<h1', $html, 'The header (status badge) re-renders with the panel.');

        // The worker moves on (another process in real life): the next poll shows it.
        $proposal->start('<simpara>x</simpara>');
        $proposal->progress(1, 3);

        $this->em->flush();
        self::assertStringContainsString('bloc 2/3', (string) $panel->refresh()->render());

        $proposal = $this->em->find(FileTranslationProposal::class, $proposal->getId()); // refresh() is a real request: the kernel reset detached it
        $proposal->fail('Échec : Ollama injoignable');

        $this->em->flush();
        $html = (string) $panel->refresh()->render();
        self::assertStringNotContainsString('data-poll', $html, 'Done: polling stops.');
        self::assertStringContainsString('Ollama injoignable', $html);
    }

    public function testAnInvalidRepositoryLinkIsRejected(): void
    {
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/projects');

        $this->client->submitForm('Ajouter', ['new_project[targetRepository]' => 'https://gitlab.com/x', 'new_project[targetLanguage]' => 'fr']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'is not a GitHub repository');
    }

    public function testSyncButtonReimportsIssuesAndRefreshesLinkedPullRequests(): void
    {
        $issue = $this->createIssue();
        $this->client->disableReboot(); // keep the fake GitHub across the GET and the POST
        // async transport is sync:// in tests: the click runs the import right away against this fake GitHub.
        self::getContainer()->set('github.client', new MockHttpClient(static fn (string $method, string $url): JsonMockResponse|\Symfony\Component\HttpClient\Response\MockResponse => match (true) {
            str_ends_with($url, '/pulls/1700') => new JsonMockResponse(['state' => 'open', 'merged_at' => null]),
            str_contains($url, '/pulls') => new JsonMockResponse([]),
            str_contains($url, '/commits') => new JsonMockResponse([['sha' => 'bbbbbbbbbb']]),
            str_contains($url, 'raw.githubusercontent.com') => new MockResponse('', ['http_code' => 404]),
            str_contains($url, '/timeline') => new JsonMockResponse([['event' => 'cross-referenced', 'source' => ['issue' => [
                'number' => 1700, 'html_url' => 'https://github.com/php/doc-es/pull/1700', 'state' => 'open',
                'pull_request' => ['merged_at' => null], 'repository' => ['full_name' => 'php/doc-es'],
            ]]]]),
            default => new JsonMockResponse([['number' => 1657, 'title' => 'Renamed on GitHub', 'html_url' => 'https://github.com/php/doc-es/issues/1657', 'body' => '']]),
        }, 'https://api.github.com'));
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/issues');

        $this->client->submitForm('Synchroniser avec GitHub');

        self::assertResponseRedirects('/issues');
        $this->em->clear();
        $synced = $this->em->find(SynchronizationIssue::class, $issue->getId());
        self::assertSame('Renamed on GitHub', $synced->getTitle());
        self::assertTrue($synced->hasActivePullRequest());

        $this->client->followRedirect();
        self::assertSelectorTextContains('[role=status]', 'Synchronisation lancée pour 1 projet(s)');
        self::assertAnySelectorTextContains('td', '#1700 open');

        $this->client->request('GET', '/issues/'.$issue->getId());
        self::assertAnySelectorTextContains('td', 'Non traduit');
    }

    public function testDiffPageShowsEnChangesSinceTheTranslatedRevision(): void
    {
        $issue = $this->createIssue();
        $file = $issue->getFileChanges()->first();
        $file->recordRevisionCheck(new \App\Synchronization\Domain\ValueObject\RevisionCheck(\App\Synchronization\Domain\Entity\FileRevisionStatus::Outdated, 'aaaaaaa', 'bbbbbbbbbb', 'PhilDaiguille', 1, 1));

        $this->em->flush();
        $this->client->disableReboot();
        self::getContainer()->set('github.client', new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse(
            str_contains($url, '/aaaaaaa/') ? "<varname>AUTH_TYPE</varname> set to the user name\n" : "<varname>AUTH_TYPE</varname> set to the username\n",
        )));
        $this->client->loginUser(new User('octocat', admin: true));

        $crawler = $this->client->request('GET', '/issues/'.$issue->getId());
        self::assertAnySelectorTextContains('td', '+1 -1');
        $this->client->click($crawler->selectLink('[diff]')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'reference/strings/functions/strlen.xml');
        self::assertAnySelectorTextContains('td', '@@ -1,1 +1,1 @@');
        self::assertAnySelectorTextContains('td', '<varname>AUTH_TYPE</varname> set to the username');
    }

    public function testIssuesAreSplitIntoNewFilesAndUpdatesWithAFilter(): void
    {
        $update = $this->createIssue(); // strlen.xml, Modified
        $new = new SynchronizationIssue($update->getProject(), 1673, 'New redirects', 'https://github.com/php/doc-es/issues/1673');
        $new->addFileChange('redirects.xml', FileChangeType::Added);

        $this->em->persist($new);
        $this->em->flush();

        $this->client->loginUser(new User('octocat', admin: true));

        $this->client->request('GET', '/issues');
        self::assertAnySelectorTextContains('h2', 'Nouveaux fichiers à traduire (1)');
        self::assertAnySelectorTextContains('h2', 'Traductions à mettre à jour (1)');
        self::assertAnySelectorTextContains('td', 'Nouveau fichier');

        $this->client->request('GET', '/issues?kind=new_file');
        self::assertSelectorCount(1, 'main h2');
        self::assertAnySelectorTextContains('td', '#1673');
        self::assertAnySelectorTextNotContains('td', '#1657');
        self::assertSelectorTextContains('nav[aria-label="Filtrer par type"] a[aria-current=page]', 'Nouveau fichier (1)');

        $this->client->request('GET', '/');
        self::assertAnySelectorTextContains('a[href="/issues?kind=new_file"]', 'Nouveaux fichiers');
    }

    public function testExternalLinksOpenInANewTab(): void
    {
        $issue = $this->createIssue();
        $this->client->loginUser(new User('octocat', admin: true));

        $crawler = $this->client->request('GET', '/issues/'.$issue->getId());

        $external = $crawler->filter('a[href^="https://"]');
        self::assertGreaterThan(0, $external->count());
        foreach ($external as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertSame('_blank', $link->getAttribute('target'), $link->getAttribute('href'));
            self::assertStringContainsString('noopener', $link->getAttribute('rel'));
        }
    }

    public function testSyncWithoutProjectSaysSo(): void
    {
        $this->client->loginUser(new User('octocat', admin: true));
        $this->client->request('GET', '/issues');

        $this->client->submitForm('Synchroniser avec GitHub');
        $this->client->followRedirect();

        self::assertSelectorTextContains('[role=status]', 'Aucun projet à synchroniser');
    }

    private function createIssue(): SynchronizationIssue
    {
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1657, 'Sync strlen', 'https://github.com/php/doc-es/issues/1657');
        $issue->addFileChange('reference/strings/functions/strlen.xml', FileChangeType::Modified);

        $this->em->persist($project);
        $this->em->persist($issue);
        $this->em->flush();

        return $issue;
    }
}
