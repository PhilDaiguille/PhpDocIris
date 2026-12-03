<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Repository\Domain\Entity\Project;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Shared\Infrastructure\Security\User;
use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\ValueObject\RevisionCheck;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\GlossaryEntry;
use App\Translation\Domain\Entity\GlossaryKind;
use App\Translation\Domain\Entity\ProposalStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Whole flow as a reviewer does it: generate (fake engine, async = sync in tests) → see diff → approve → open PR.
 */
final class TranslationWorkflowTest extends WebTestCase
{
    private const string EN_OLD = "<?xml version=\"1.0\"?>\n<sect1>\n <simpara>\n  <varname>AUTH_TYPE</varname> holds the user name.\n </simpara>\n</sect1>\n";

    private const string ES = "<?xml version=\"1.0\"?>\n<!-- EN-Revision: aaaaaaa Maintainer: PhilDaiguille Status: ready -->\n<sect1>\n <simpara>\n  <varname>AUTH_TYPE</varname> contiene el nombre de usuario.\n </simpara>\n</sect1>\n";

    /** @var list<array{string, string, ?array<mixed>}> */
    private array $calls = [];

    /** @var list<string> */
    private array $auth = [];

    private ?JsonMockResponse $forkSync = null;

    private string $esAtBase = self::ES;

    /** Same fake GitHub for another translation: php/doc-<lang> is served like php/doc-es. */
    private string $lang = 'es';

    public function testFromOutdatedFileToPullRequest(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // What GitHubAuthenticator does at login.
        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'octocat-oauth-token', 'read:user,user:email,public_repo');

        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1647, '[Sync EN] http-auth', 'https://github.com/php/doc-es/issues/1647');
        $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified)
            ->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'aaaaaaa', 'bbbbbbb', 'PhilDaiguille', 1, 1));
        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        // 1. Generate
        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton("Générer avec l'IA")->form());
        $crawler = $client->followRedirect();

        $em->clear();
        $proposal = $em->getRepository(FileTranslationProposal::class)->findOneBy([]);
        self::assertSame(ProposalStatus::Ready, $proposal->getStatus());
        self::assertSame([], $proposal->getErrors());
        self::assertStringContainsString('[es]   <varname>AUTH_TYPE</varname> holds the username.', (string) $proposal->getProposedContent());
        self::assertStringContainsString('EN-Revision: bbbbbbb', (string) $proposal->getProposedContent());
        self::assertSame('review_required', $em->find(SynchronizationIssue::class, $issue->getId())->getStatus());
        self::assertSelectorTextContains('section[data-live-name-value="IssueUpdatePanel"]', '1/1 bloc(s) mis à jour');
        self::assertAnySelectorTextContains('td', 'EN-Revision: bbbbbbb');

        // 1b. Hand correction (browser sends CRLF)
        $edited = str_replace('[es]   <varname>AUTH_TYPE</varname>', '[es] corregido <varname>AUTH_TYPE</varname>', (string) $proposal->getProposedContent());
        $client->submit($crawler->selectButton('Enregistrer la correction')->form(), ['content' => str_replace("\n", "\r\n", $edited)]);
        $crawler = $client->followRedirect();
        $em->clear();
        self::assertSame($edited, $em->find(FileTranslationProposal::class, $proposal->getId())->getProposedContent());

        // 2. Human approval
        $client->submit($crawler->selectButton('Valider la proposition')->form());
        $crawler = $client->followRedirect();
        $em->clear();
        self::assertSame(ProposalStatus::Approved, $em->find(FileTranslationProposal::class, $proposal->getId())->getStatus());

        // 3. Pull request
        $client->submit($crawler->selectButton('Créer la PR')->form());
        $client->followRedirect();

        $em->clear();
        $pr = $em->getRepository(PullRequest::class)->findOneBy([]);
        self::assertSame('open', $pr->getState(), (string) $pr->getError());
        self::assertSame('sync/es-1647', $pr->getBranch());
        self::assertSame(1700, $pr->getGithubNumber());
        $synced = $em->find(SynchronizationIssue::class, $issue->getId());
        self::assertSame('published', $synced->getStatus());
        self::assertTrue($synced->hasActivePullRequest());

        self::assertSame(['Authorization: Bearer octocat-oauth-token'], array_values(array_unique($this->auth)), "Published with the reviewer's own token");
        $tree = $this->call('POST', '/repos/octocat/doc-es/git/trees');
        self::assertSame('features/http-auth.xml', $tree['tree'][0]['path']);
        self::assertStringContainsString('EN-Revision: bbbbbbb', $tree['tree'][0]['content']);
        self::assertStringContainsString('[es] corregido <varname>AUTH_TYPE</varname>', $tree['tree'][0]['content'], 'The hand correction is what gets published');
        $pullRequest = $this->call('POST', '/repos/php/doc-es/pulls');
        self::assertTrue($pullRequest['draft'], 'Draft is checked by default');
        self::assertSame('octocat:sync/es-1647', $pullRequest['head']);
        self::assertSame('master', $pullRequest['base']);
        self::assertStringStartsWith('Closes #1647', $pullRequest['body']);

        // 4. The hand correction counts against the model
        self::assertTrue($em->find(FileTranslationProposal::class, $proposal->getId())->isEditedByReviewer());
        $client->request('GET', '/');
        self::assertSelectorTextContains('main', 'Qualité des modèles');
        self::assertAnySelectorTextContains('tr', '1 1 100 %');
    }

    public function testANewFileIsTranslatedWithTheConnectedReviewerAsMaintainer(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1680, '[Sync EN] new page', 'https://github.com/php/doc-es/issues/1680');
        $issue->addFileChange('features/new-page.xml', FileChangeType::Added)
            ->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Untranslated, enHeadRevision: 'ccccccc', linesAdded: 6));
        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        self::assertSelectorTextContains('h1', 'Nouveau fichier');
        $client->submit($crawler->selectButton("Générer avec l'IA")->form());
        $client->followRedirect();

        $em->clear();
        $proposal = $em->getRepository(FileTranslationProposal::class)->findOneBy([]);
        self::assertTrue($proposal->isNewFile());
        self::assertSame(ProposalStatus::Ready, $proposal->getStatus(), implode("\n", $proposal->getErrors()));
        self::assertStringStartsWith("<?xml version=\"1.0\"?>\n<!-- EN-Revision: ccccccc Maintainer: octocat Status: ready -->\n<!-- Reviewed: no -->", (string) $proposal->getProposedContent());
        self::assertStringContainsString('[es]   Short text.', (string) $proposal->getProposedContent());
        self::assertStringContainsString('echo strlen($s);', (string) $proposal->getProposedContent());
        self::assertSelectorTextContains('section[data-live-name-value="IssueUpdatePanel"]', 'ORIGINAL EN → TRADUCTION PROPOSÉE (nouveau fichier)');
        self::assertSelectorTextContains('section[data-live-name-value="IssueUpdatePanel"]', '1/1 bloc(s) traduit(s)');
    }

    public function testABrokenHandEditIsKeptButCannotBeApproved(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1647, '[Sync EN] http-auth', 'https://github.com/php/doc-es/issues/1647');
        $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified)
            ->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'aaaaaaa', 'bbbbbbb', 'PhilDaiguille', 1, 1));
        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton("Générer avec l'IA")->form());
        $crawler = $client->followRedirect();

        $client->submit($crawler->selectButton('Enregistrer la correction')->form(), ['content' => "<sect1>\n <simpara>oops</sect1>\n"]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('body', 'le XML est invalide');

        $client->submit($crawler->selectButton('Valider la proposition')->form());
        $client->followRedirect();

        $em->clear();
        $proposal = $em->getRepository(FileTranslationProposal::class)->findOneBy([]);
        self::assertSame("<sect1>\n <simpara>oops</sect1>\n", $proposal->getProposedContent(), 'The reviewer text is never lost');
        self::assertNotSame([], $proposal->getErrors());
        self::assertSame(ProposalStatus::Ready, $proposal->getStatus());
        self::assertSame('review_required', $em->find(SynchronizationIssue::class, $issue->getId())->getStatus());
    }

    public function testAnOutdatedRevcheckFileWithoutIssueGoesToADraftPullRequest(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        self::getContainer()->set('php_doc.client', new MockHttpClient(static fn (): MockResponse => new MockResponse(
            "<a href='?p=plain&amp;lang=es&amp;hbp=aaaaaaa&amp;f=features/http-auth.xml&amp;c=off'>[diff]</a>",
        ), 'https://doc.php.net'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'octocat-oauth-token', 'read:user,user:email,public_repo');
        $em->persist($project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es'));
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        // 1. Pick the file in the revcheck list (a lazy turbo-frame of /projects)
        $crawler = $client->request('GET', '/projects/'.$project->getId().'/revcheck');
        $client->submit($crawler->selectButton('features/http-auth.xml')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('h1', '[Manuel] Mise à jour de features/http-auth.xml');
        self::assertAnySelectorTextContains('td', 'Traduction obsolète');

        // 2. Generate, approve, publish as draft
        $client->submit($crawler->selectButton("Générer avec l'IA")->form());
        $crawler = $client->followRedirect();
        $client->submit($crawler->selectButton('Valider la proposition')->form());
        $crawler = $client->followRedirect();
        $client->submit($crawler->selectButton('Créer la PR')->form());
        $client->followRedirect();

        $em->clear();
        $pr = $em->getRepository(PullRequest::class)->findOneBy([]);
        self::assertSame('open', $pr->getState(), (string) $pr->getError());
        self::assertSame('sync/es-features-http-auth', $pr->getBranch());
        $body = $this->call('POST', '/repos/php/doc-es/pulls');
        self::assertTrue($body['draft']);
        self::assertSame('[Sync EN] features/http-auth.xml', $body['title']);
        self::assertStringNotContainsString('Closes', $body['body']);
        self::assertStringContainsString('Sync `features/http-auth.xml` with php/doc-en@bbbbbbb', $body['body']);

        // 3. Picking it again: the published work is kept, a fresh manual issue starts
        $crawler = $client->request('GET', '/projects/'.$project->getId().'/revcheck');
        $client->submit($crawler->selectButton('features/http-auth.xml')->form());
        self::assertSame(2, $em->getRepository(SynchronizationIssue::class)->count([]));
    }

    public function testAForkBlockedByUpstreamWorkflowChangesGivesAClearInstruction(): void
    {
        // Real GitHub answer when the fork lags behind and upstream changed .github/workflows.
        $this->forkSync = new JsonMockResponse(['message' => 'refusing to allow an OAuth App to create or update workflow `.github/workflows/check-xml.yml` without `workflow` scope'], ['http_code' => 422]);
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'octocat-oauth-token', 'read:user,user:email,public_repo');
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1647, '[Sync EN] x', 'u');
        $file = $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified);
        $issue->setStatus('approved');
        $proposal = new FileTranslationProposal($file);
        $proposal->start('old');
        $proposal->complete(new \App\Translation\Domain\ValueObject\FileUpdateResult('new', 1, 1, [], 'fake', 'm'));
        $proposal->approve();
        foreach ([$project, $issue, $proposal] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton('Créer la PR')->form());
        $client->followRedirect();

        $em->clear();
        $pr = $em->getRepository(PullRequest::class)->findOneBy([]);
        self::assertSame('failed', $pr->getState());
        self::assertStringContainsString('Clique « Sync fork » sur https://github.com/octocat/doc-es', (string) $pr->getError());
        self::assertSelectorTextContains('section[data-live-name-value="IssueUpdatePanel"]', 'Sync fork');
        self::assertCount(0, array_filter($this->calls, static fn (array $c): bool => str_ends_with($c[1], '/git/refs')), 'Stopped before touching branches');
    }

    public function testATranslationEditedUpstreamSinceGenerationIsNotOverwritten(): void
    {
        $this->esAtBase = str_replace('contiene', 'guarda', self::ES); // a translator merged a fix meanwhile
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'octocat-oauth-token', 'read:user,user:email,public_repo');
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1647, '[Sync EN] x', 'u');
        $file = $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified);
        $issue->setStatus('approved');
        $proposal = new FileTranslationProposal($file);
        $proposal->start(self::ES);
        $proposal->complete(new \App\Translation\Domain\ValueObject\FileUpdateResult('new', 1, 1, [], 'fake', 'm'));
        $proposal->approve();
        foreach ([$project, $issue, $proposal] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton('Créer la PR')->form());
        $client->followRedirect();

        $em->clear();
        $pr = $em->getRepository(PullRequest::class)->findOneBy([]);
        self::assertSame('failed', $pr->getState());
        self::assertStringContainsString('features/http-auth.xml', (string) $pr->getError());
        self::assertStringContainsString('Regénère', (string) $pr->getError());
        self::assertCount(0, array_filter($this->calls, static fn (array $c): bool => str_ends_with($c[1], '/git/trees')), 'Nothing pushed');
    }

    public function testAFrenchProjectGoesThroughTheSameFlowWithItsStyleRules(): void
    {
        $this->lang = 'fr';
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'octocat-oauth-token', 'read:user,user:email,public_repo');
        $project = new Project('php/doc-fr', 'php/doc-en', 'php/doc-fr', 'en', 'fr');
        $issue = new SynchronizationIssue($project, 2001, '[Sync EN] http-auth', 'https://github.com/php/doc-fr/issues/2001');
        $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified)
            ->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'aaaaaaa', 'bbbbbbb', 'PhilDaiguille', 1, 1));
        // a doc-fr TRADUCTIONS.txt "INTERDIT" rule, as StyleGuide::sync imports it
        $em->persist(new GlossaryEntry($project, 'fr', 'username', "nom d'utilisateur", GlossaryKind::Forbidden));
        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton("Générer avec l'IA")->form());
        $crawler = $client->followRedirect();

        $em->clear();
        $proposal = $em->getRepository(FileTranslationProposal::class)->findOneBy([]);
        self::assertSame(ProposalStatus::Ready, $proposal->getStatus());
        self::assertStringContainsString('[fr]', (string) $proposal->getProposedContent());
        self::assertStringContainsString("« username » → « nom d'utilisateur »", implode("\n", $proposal->getErrors()), 'doc-fr style rule flagged');

        $client->submit($crawler->selectButton('Valider la proposition')->form());
        $crawler = $client->followRedirect();
        $client->submit($crawler->selectButton('Créer la PR')->form());
        $client->followRedirect();

        $em->clear();
        $pr = $em->getRepository(PullRequest::class)->findOneBy([]);
        self::assertSame('open', $pr->getState(), (string) $pr->getError());
        self::assertSame('sync/fr-2001', $pr->getBranch());
        self::assertStringStartsWith('Closes #2001', $this->call('POST', '/repos/php/doc-es/pulls')['body']);
    }

    public function testAFileAlreadyUpdatedOnGitHubIsNotUpdatedTwice(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set('github.client', $this->fakeGitHub());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1647, '[Sync EN] http-auth', 'https://github.com/php/doc-es/issues/1647');
        // our sync saw aaaaaaa, but the file on GitHub is already at the EN head
        $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified)
            ->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'ccccccc', 'aaaaaaa', 'PhilDaiguille', 1, 1));
        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton("Générer avec l'IA")->form());
        $client->followRedirect();

        $em->clear();
        $proposal = $em->getRepository(FileTranslationProposal::class)->findOneBy([]);
        self::assertSame(ProposalStatus::Failed, $proposal->getStatus());
        self::assertStringContainsString('Déjà à jour sur GitHub', implode("\n", $proposal->getErrors()));
    }

    public function testAnInvalidManualPathIsRejected(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $em->persist($project);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/projects');
        $client->submit($crawler->selectButton('Traiter ce fichier')->form(['path' => '../../etc/passwd.xml']));
        $client->followRedirect();

        self::assertSelectorTextContains('[role=status]', 'Chemin invalide');
        self::assertSame(0, $em->getRepository(SynchronizationIssue::class)->count([]));
    }

    public function testPublishingWithoutThePublicRepoScopeAsksToReconnect(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'old-token', 'read:user,user:email');
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1647, 't', 'u');
        $issue->setStatus('approved');

        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());
        $client->submit($crawler->selectButton('Créer la PR')->form());
        $client->followRedirect();

        self::assertSelectorTextContains('[role=status]', 'reconnecte-toi');
        self::assertSame(0, $em->getRepository(PullRequest::class)->count([]));
    }

    public function testGenerationIsRefusedWhenAPullRequestAlreadyHandlesTheIssue(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1646, 't', 'u');
        $issue->addFileChange('a.xml', FileChangeType::Modified)->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'a', 'b'));
        $issue->linkPullRequests([['number' => 1648, 'url' => 'https://github.com/php/doc-es/pull/1648', 'state' => 'open', 'repository' => 'php/doc-es']]);
        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());

        self::assertCount(0, $crawler->selectButton("Générer avec l'IA"));
        self::assertSelectorTextContains('section[data-live-name-value="IssueUpdatePanel"]', 'Une PR existe déjà');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function githubStates(): iterable
    {
        yield 'closed without merge: work can be redone' => ['closed', 'analyzed', true];
        yield 'merged: nothing more to do' => ['merged', 'merged', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('githubStates')]
    public function testOurPullRequestClosedOrMergedOnGitHubIsPickedUpOnTheIssuePage(string $githubState, string $issueStatus, bool $canGenerate): void
    {
        $client = self::createClient();
        self::getContainer()->set('github.client', new MockHttpClient(static fn (string $method, string $url): JsonMockResponse => match (true) {
            str_ends_with($url, '/repos/php/doc-es/pulls/1697') => new JsonMockResponse(['state' => 'closed', 'merged_at' => 'merged' === $githubState ? '2026-11-28T10:00:00Z' : null]),
            default => throw new \LogicException("Unexpected {$method} {$url}"),
        }, 'https://api.github.com'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, null, 'features/http-auth.xml', 'u');
        $issue->addFileChange('features/http-auth.xml', FileChangeType::Modified)->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'a', 'b'));
        $issue->setStatus('published');
        $pr = new PullRequest($issue, 'sync/es-features-http-auth');
        $pr->markOpened(1697, 'https://github.com/php/doc-es/pull/1697');

        $issue->linkPullRequests([['number' => 1697, 'url' => 'https://github.com/php/doc-es/pull/1697', 'state' => 'open', 'repository' => 'php/doc-es', 'reason' => 'ours']]);
        $em->persist($project);
        $em->persist($issue);
        $em->persist($pr);
        $em->flush();

        $client->loginUser(new User('octocat', admin: true));

        $crawler = $client->request('GET', '/issues/'.$issue->getId());

        self::assertCount($canGenerate ? 1 : 0, $crawler->selectButton("Générer avec l'IA"));
        $em->clear();
        self::assertSame($githubState, $em->find(PullRequest::class, $pr->getId())->getState());
        self::assertSame($issueStatus, $em->find(SynchronizationIssue::class, $issue->getId())->getStatus());
    }

    private function fakeGitHub(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse|JsonMockResponse {
            $url = str_replace("doc-{$this->lang}", 'doc-es', $url);
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $this->calls[] = [$method, $path, isset($options['body']) ? json_decode((string) $options['body'], true) : null];
            if (!str_contains($url, 'raw.githubusercontent.com') && !str_ends_with($path, '/pulls/1700')) { // state refresh = read-only
                foreach ($options['headers'] ?? [] as $header) {
                    if (str_starts_with($header, 'Authorization:')) {
                        $this->auth[] = $header;
                    }
                }
            }

            return match (true) {
                str_contains($url, 'raw.githubusercontent.com/php/doc-es/master/') => new MockResponse(self::ES),
                str_contains($url, 'raw.githubusercontent.com/php/doc-es/base-sha/') => new MockResponse($this->esAtBase),
                '/repos/php/doc-en/commits' === $path => new JsonMockResponse([['sha' => 'bbbbbbb']]),
                str_contains($url, 'raw.githubusercontent.com/php/doc-en/aaaaaaa/') => new MockResponse(self::EN_OLD),
                str_contains($url, 'raw.githubusercontent.com/php/doc-en/ccccccc/') => new MockResponse("<?xml version=\"1.0\"?>\n<!-- \$Revision\$ -->\n<sect1>\n <para>\n  Short text.\n </para>\n <programlisting>\n<![CDATA[\necho strlen(\$s);\n]]>\n </programlisting>\n</sect1>\n"),
                str_contains($url, 'raw.githubusercontent.com/php/doc-en/bbbbbbb/') => new MockResponse(str_replace('user name', 'username', self::EN_OLD)),
                '/user' === $path => new JsonMockResponse(['login' => 'octocat']),
                '/repos/php/doc-es/forks' === $path => new JsonMockResponse(['full_name' => 'octocat/doc-es'], ['http_code' => 202]),
                '/repos/octocat/doc-es' === $path => new JsonMockResponse(['full_name' => 'octocat/doc-es']),
                '/repos/octocat/doc-es/merge-upstream' === $path => $this->forkSync ?? new JsonMockResponse(['merge_type' => 'fast-forward']),
                '/repos/php/doc-es/git/ref/heads/master' === $path => new JsonMockResponse(['object' => ['sha' => 'base-sha']]),
                '/repos/php/doc-es/git/commits/base-sha' === $path => new JsonMockResponse(['tree' => ['sha' => 'base-tree']]),
                '/repos/octocat/doc-es/git/trees' === $path => new JsonMockResponse(['sha' => 'new-tree']),
                '/repos/octocat/doc-es/git/commits' === $path => new JsonMockResponse(['sha' => 'new-commit']),
                '/repos/octocat/doc-es/git/refs' === $path => new JsonMockResponse(['ref' => 'refs/heads/sync/es-1647'], ['http_code' => 201]),
                '/repos/php/doc-es/pulls/1700' === $path => new JsonMockResponse(['state' => 'open', 'merged_at' => null]),
                '/repos/php/doc-es/pulls' === $path && 'GET' === $method => new JsonMockResponse([]),
                '/repos/php/doc-es/pulls' === $path => new JsonMockResponse(['number' => 1700, 'html_url' => 'https://github.com/php/doc-es/pull/1700'], ['http_code' => 201]),
                default => throw new \LogicException("Unexpected {$method} {$url}"),
            };
        }, 'https://api.github.com');
    }

    /** @return array<mixed> */
    private function call(string $method, string $path): array
    {
        foreach ($this->calls as [$m, $p, $body]) {
            if ($m === $method && $p === $path) {
                return $body;
            }
        }
        self::fail("No {$method} {$path}");
    }
}
