<?php

namespace App\Tests\Controller;

use App\Entity\Courses;
use App\Entity\Exercice;
use App\Entity\Program;
use App\Entity\Sections;
use App\Entity\TrainingExercise;
use App\Entity\User;
use App\Enum\CourseContentType;
use App\Services\FillBlanksDocument;
use App\Tests\Support\QuizPlayerFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TrainingControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var array{?string, ?string} */
    private array $previousUrls;

    protected function setUp(): void
    {
        $this->previousUrls = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertTrue($this->em->getConnection()->getParams()['memory']);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        [$_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL']] = $this->previousUrls;
        if (null === $_ENV['DATABASE_URL']) {
            unset($_ENV['DATABASE_URL']);
        }
        if (null === $_SERVER['DATABASE_URL']) {
            unset($_SERVER['DATABASE_URL']);
        }
    }

    public function testAnonymousVisitorIsSentToLoginAndHasNoTrainingTab(): void
    {
        $this->client->request('GET', '/entrainement');
        self::assertResponseRedirects('http://localhost/login');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.navbar a[href="/login"]');
        self::assertSelectorNotExists('.navbar a[href="/entrainement"]');
        foreach (['/entrainement/exercices', '/entrainement/exercices/modules/12', '/entrainement/resultats', '/entrainement/resultats/modules/12'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('http://localhost/login');
        }
    }

    public function testUserWithoutPurchasesCanOpenTrainingFromResults(): void
    {
        $this->loginWithoutPurchase();

        $results = $this->client->request('GET', '/mes-resultats');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.navbar a.active[aria-current="page"][href="/mes-resultats"]');
        self::assertSelectorNotExists('.navbar a[href="/entrainement"].active, .navbar a[href="/entrainement"][aria-current]');
        $menu = $results->filter('.navbar-collapse .navbar-nav')->first();
        $training = $menu->selectLink('Entraînement');
        self::assertSame('/entrainement', $training->attr('href'));
        self::assertSame('🎯', $training->filter('span[aria-hidden="true"]')->text());
        self::assertSame('🎯 Entraînement', $training->text());
        $item = $training->ancestors()->first();
        $previous = $item->previousAll();
        self::assertSame('/mes-resultats', $previous->first()->selectLink('Mes résultats')->attr('href'));
        self::assertSame('/ma-formation', $previous->eq(1)->selectLink('Ma formation')->attr('href'));
        self::assertSame('/mon-abonnement', $item->nextAll()->first()->selectLink('Mon abonnement')->attr('href'));

        $page = $this->client->click($training->link());
        self::assertResponseStatusCodeSame(200);
        self::assertRouteSame('app_training_index');
        self::assertCount(1, $page->filter('.navbar [aria-current]'));
        self::assertSelectorExists('.navbar a.active[aria-current="page"][href="/entrainement"]');
        $crumbs = $page->filter('main nav[aria-label="Fil d’Ariane"] li');
        self::assertCount(2, $crumbs);
        self::assertSame('/', $crumbs->first()->selectLink('Accueil')->attr('href'));
        self::assertSame('Entraînement', $crumbs->last()->filter('[aria-current="page"]')->text());
        self::assertCount(1, $page->filter('h1'));
        self::assertSelectorTextSame('h1', 'Entraînement');
        self::assertSelectorTextSame('main header p', 'Un espace facultatif pour pratiquer à votre rythme.');

        self::assertSame(['Exercices interactifs', 'Dictées de renforcement', 'Mes résultats d’entraînement'],
            $page->filter('main .training-card h2')->extract(['_text']));
        self::assertCount(3, $page->filter('main .training-card [aria-hidden="true"]'));
        self::assertSelectorCount(1, 'article.training-card');
        self::assertSelectorTextSame('article.training-card h2', 'Dictées de renforcement');
        self::assertSelectorCount(2, 'a.training-card');
        self::assertSelectorTextSame('a.training-card[href="/entrainement/exercices"] h2', 'Exercices interactifs');
        self::assertSelectorTextSame('a.training-card[href="/entrainement/resultats"] h2', 'Mes résultats d’entraînement');
        self::assertSelectorNotExists('main article :is(a, button, input, select, textarea, summary), main [tabindex], main [role="button"], main [role="link"], main [onclick]');

        $this->client->click($page->filter('.navbar')->selectLink('Mes résultats')->link());
        self::assertResponseIsSuccessful();
        self::assertRouteSame('app_quiz_results');
        self::assertSelectorExists('.navbar a.active[aria-current="page"][href="/mes-resultats"]');
        self::assertSelectorNotExists('.navbar a[href="/entrainement"].active, .navbar a[href="/entrainement"][aria-current]');
    }

    public function testEmptyCatalogueWithoutPurchase(): void
    {
        $this->loginWithoutPurchase();
        $home = $this->client->request('GET', '/entrainement');
        $this->client->click($home->selectLink('Exercices interactifs')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Exercices interactifs');
        self::assertSelectorTextSame('main header p', 'Choisissez un module pour retrouver ses exercices.');
        self::assertSelectorTextSame('main > p', 'Aucun exercice interactif n’est disponible pour le moment.');
        self::assertSelectorNotExists('.results-module, .results-progress, main [data-course-resume]');
        self::assertSelectorExists('main .breadcrumb a[href="/entrainement"]');
    }

    public function testEmptyPersonalResultsLinkToCatalogue(): void
    {
        $this->loginWithoutPurchase();
        $home = $this->client->request('GET', '/entrainement');
        $results = $this->client->click($home->selectLink('Mes résultats d’entraînement')->link());
        self::assertResponseIsSuccessful();
        self::assertRouteSame('app_training_results');
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorTextSame('h1', 'Mes résultats d’entraînement');
        self::assertSelectorTextContains('main', 'Vous n’avez encore aucune tentative');
        self::assertSelectorNotExists('main article, main details');
        $this->client->click($results->selectLink('Découvrir les exercices')->link());
        self::assertResponseIsSuccessful();
        self::assertRouteSame('app_training_exercises');
    }

    public function testPersonalResultsRetainHistoricalScoresAndFollowPublication(): void
    {
        $learner = $this->loginWithoutPurchase();
        $other = QuizPlayerFactory::user('autre@example.test')->setRoles([]);
        $this->em->persist($other);
        $program = $this->program('formation-en-orthographe');
        $second = $this->section($program, 'Module B', 2);
        $first = $this->section($program, 'Module A', 1);
        $shared = $this->exercise($first, 'Accents', 0);
        $another = $this->exercise($first, 'Accords', 1);
        $last = $this->exercise($second, 'Participes', 0);
        $private = $this->exercise($second, 'Autre élève uniquement', 1);
        $untried = $this->section($program, 'Module C', 3);
        $this->exercise($untried, 'Exercice à découvrir', 0);
        $this->exercise($first, 'Accord inédit', 2);
        $this->em->flush();
        $db = $this->em->getConnection();
        foreach ([
            [$learner, $shared, '2026-11-28 21:00:00', 11, 12],
            [$other, $shared, '2026-11-30 13:00:00', 3, 7],
            [$learner, $shared, '2026-11-29 14:08:00', 4, 8],
            [$learner, $last, '2026-11-28 12:00:00', 1, 1],
            [$learner, $another, '2026-11-28 11:00:00', 0, 1],
            [$other, $private, '2026-11-30 10:00:00', 2, 3],
        ] as [$user, $exercise, $date, $score, $total]) {
            $db->insert('training_exercise_attempt', [
                'id' => bin2hex(random_bytes(16)), 'user_id' => $user->getId(), 'exercise_id' => $exercise->getId(),
                'submitted_at' => $date, 'score' => $score, 'total' => $total,
            ]);
        }
        $snapshot = 'SELECT * FROM training_exercise_attempt ORDER BY id';
        $before = $db->fetchAllAssociative($snapshot);
        $url = '/entrainement/resultats';
        foreach ([true, false] as $published) {
            if (!$published) {
                $this->unpublish($shared);
            }
            $results = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame(['Module A', 'Module B', 'Module C'], $results->filter('.results-module h2')->extract(['_text']));
            self::assertSame(['2 exercices pratiqués sur 3', '1 exercice pratiqué sur 2', '0 exercice pratiqué sur 1'],
                $results->filter('.results-module .results-muted')->extract(['_text']));
            self::assertSelectorNotExists('main article, main details');
            $this->client->click($results->selectLink('Module C')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'aucun exercice de ce module');
            self::assertSelectorExists('main a[href="/entrainement/exercices/modules/'.$untried->getId().'"]');
            $detail = $this->client->click($results->selectLink('Module B')->link());
            self::assertSame(['Participes'], $detail->filter('main article h2')->extract(['_text']));
            $detail = $this->client->click($results->selectLink('Module A')->link());
            self::assertResponseIsSuccessful();
            self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertSelectorTextSame('h1', 'Module A');
            self::assertSelectorExists('main .breadcrumb a[href="/entrainement/resultats"]');
            self::assertSame(['Accents', 'Accords'], $detail->filter('main article h2')->extract(['_text']));
            $card = $detail->filter('main article')->first();
            self::assertStringContainsString('4/8 · 2 tentatives', $card->filter('p')->text());
            self::assertSame(['29/11/2026 à 15:08 · 4/8', '28/11/2026 à 22:00 · 11/12'], $card->filter('details li')->each(static fn ($li) => $li->text()));
            self::assertCount(0, $card->filter('details[open]'));
            self::assertCount($published ? 1 : 0, $card->selectLink('Refaire l’exercice'));
            if ($published) {
                self::assertSame('/entrainement/exercices/'.$shared->getId(), $card->selectLink('Refaire l’exercice')->attr('href'));
            }
        }
        $this->client->loginUser($other);
        $results = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $detail = $this->client->click($results->selectLink('Module A')->link());
        self::assertSame(['Accents'], $detail->filter('main article h2')->extract(['_text']));
        self::assertSelectorTextContains('main article p', '3/7 · 1 tentative');
        self::assertSame(['3/7'], $detail->filter('details strong')->extract(['_text']));
        $detail = $this->client->click($results->selectLink('Module B')->link());
        self::assertSame(['Autre élève uniquement'], $detail->filter('main article h2')->extract(['_text']));
        self::assertSame(['2/3'], $detail->filter('details strong')->extract(['_text']));
        $this->unpublish($private);
        $this->unpublish($last);
        $newUser = QuizPlayerFactory::user('sans-historique@example.test')->setRoles([]);
        $this->em->persist($newUser);
        $this->em->flush();
        $this->client->loginUser($newUser);
        $this->client->request('GET', $url.'/modules/'.$second->getId());
        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $db->fetchAllAssociative($snapshot));
    }

    public function testPublishedCatalogueAndDirectAccessFollowPublication(): void
    {
        $this->loginWithoutPurchase();
        $program = $this->program('formation-en-orthographe');
        $last = $this->section($program, 'Dernier', 9);
        $first = $this->section($program, 'Premier', 2);
        $tied = $this->section($program, 'Même position', 2);
        $drafts = $this->section($program, 'Brouillons', 0);
        $external = $this->section($this->program('autre'), 'Hors programme', 0);
        $legacy = $this->section($program, 'Anciens exercices', 1);
        $clickWords = (new Exercice())->setTitle('Ancien exercice')->setInstruction('Cliquez.');
        $course = (new Courses())->setName('Ancien cours')->setSlug('ancien')->setSection($legacy)
            ->setContentType(CourseContentType::Exercise)->setExercice($clickWords);
        $this->em->persist($clickWords);
        $this->em->persist($course);

        $later = $this->exercise($first, 'En dernier', 3);
        $earlier = $this->exercise($first, 'Premier titre <em>brut</em>', 1);
        $samePosition = $this->exercise($first, 'À égalité', 1);
        $this->exercise($first, 'Titre en brouillon', 0, false);
        $this->exercise($drafts, 'Seulement en brouillon', 0, false);
        $this->exercise($external, 'Exercice externe', 0);
        $this->exercise($last, 'Seul exercice', 0);
        $this->exercise($tied, 'Autre module', 0);
        $this->em->flush();

        $catalogue = '/entrainement/exercices';
        $page = $this->client->request('GET', $catalogue);
        self::assertResponseIsSuccessful();
        self::assertSame(['Premier', 'Même position', 'Dernier'], $page->filter('.results-module h2')->extract(['_text']));
        self::assertSame(['3 exercices', '1 exercice', '1 exercice'], $page->filter('.results-module .results-muted')->extract(['_text']));
        self::assertSelectorExists('.navbar a.active[aria-current="page"][href="/entrainement"]');
        self::assertStringNotContainsString('secrète', $this->client->getResponse()->getContent());

        $moduleLink = $page->selectLink('Premier')->link();
        $page = $this->client->click($moduleLink);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Premier');
        $rows = $page->filter('main ul > li');
        $titles = $rows->each(static function ($row) {
            self::assertCount(1, $row->filter('a'));
            self::assertCount(1, $row->filter('a[href][data-turbo-prefetch="false"] svg[aria-hidden="true"]'));

            self::assertSame('Exercice à trous', $row->filter('.training-exercise-caption')->text());

            return $row->filter('.training-notion')->text();
        });
        self::assertSame(['Premier titre <em>brut</em>', 'À égalité', 'En dernier'], $titles);
        self::assertSelectorExists('main ul a[href="/entrainement/exercices/'.$earlier->getId().'"]');
        self::assertSelectorNotExists('main ul :is(button, em, input)');
        self::assertStringNotContainsString('secrète', $this->client->getResponse()->getContent());
        self::assertSelectorExists('.navbar a.active[aria-current="page"][href="/entrainement"]');
        $this->client->click($page->filter('.breadcrumb')->selectLink('Exercices interactifs')->link());
        self::assertRouteSame('app_training_exercises');

        foreach ([$drafts->getId(), $legacy->getId(), $external->getId(), 999999] as $id) {
            $this->client->request('GET', $catalogue.'/modules/'.$id);
            self::assertResponseStatusCodeSame(404);
        }

        $this->unpublish($later);
        $this->client->request('GET', $catalogue);
        self::assertSelectorTextSame('.results-module .results-muted', '2 exercices');
        $page = $this->client->click($moduleLink);
        self::assertCount(2, $page->filter('main ul > li'));
        $this->unpublish($samePosition);
        $this->unpublish($earlier);
        $page = $this->client->request('GET', $catalogue);
        self::assertSame(['Même position', 'Dernier'], $page->filter('.results-module h2')->extract(['_text']));
        $this->client->click($moduleLink);
        self::assertResponseStatusCodeSame(404);
    }

    public function testModuleMarksOnlyThisLearnersRecordedAttempts(): void
    {
        $learner = $this->loginWithoutPurchase();
        $other = QuizPlayerFactory::user('autre@example.test')->setRoles([]);
        $this->em->persist($other);
        $section = $this->section($this->program('formation-en-orthographe'), 'Module 1', 1);
        $old = $this->exercise($section, 'Ancien exercice', 1);
        $new = $this->exercise($section, 'Nouvel exercice', 2);
        $this->em->flush();
        $this->em->getConnection()->insert('training_exercise_attempt', [
            'id' => bin2hex(random_bytes(16)), 'user_id' => $learner->getId(), 'exercise_id' => $old->getId(),
            'submitted_at' => '2025-01-15 12:00:00', 'score' => 1, 'total' => 1,
        ]);
        $module = '/entrainement/exercices/modules/'.$section->getId();
        $practiced = '.training-module-exercises a[aria-label*=" — Déjà pratiqué"]';
        $page = $this->client->request('GET', $module);
        self::assertSelectorCount(1, $practiced);
        self::assertSame('/entrainement/exercices/'.$old->getId(), $page->filter($practiced)->attr('href'));
        self::assertSame($old->getTitle().' — Déjà pratiqué', $page->filter($practiced)->attr('aria-label'));
        self::assertSelectorTextSame('.training-module-count', '1 exercice tenté sur 2');
        $this->client->loginUser($other);
        $page = $this->client->request('GET', $module);
        self::assertSelectorNotExists($practiced);
        $form = $this->client->click($page->selectLink($new->getTitle())->link());
        $page = $this->client->click($form->selectLink('Module 1')->link());
        self::assertSelectorNotExists($practiced);
        self::assertSelectorCount(2, '.training-module-exercises a[aria-label*=" — Non tenté"]');
        self::assertSelectorTextSame('.training-module-count', '0 exercice tenté sur 2');

        for ($submission = 1; $submission <= 2; ++$submission) {
            $form = $this->client->click($page->selectLink($new->getTitle())->link());
            $result = $this->client->submit($form->selectButton('Vérifier mes réponses')->form());
            self::assertSelectorTextSame('#training-score', '0 réponse juste sur 1');
            $page = $this->client->click($result->selectLink('Module 1')->link());
            self::assertSelectorCount(2, '.training-module-exercises li');
            self::assertSelectorCount(1, $practiced);
            self::assertSelectorTextSame('.training-module-count', '1 exercice tenté sur 2');
            self::assertSame('/entrainement/exercices/'.$new->getId(), $page->filter($practiced)->attr('href'));
        }
        $this->client->loginUser($learner);
        $page = $this->client->request('GET', $module);
        self::assertSelectorCount(1, $practiced);
        self::assertSame('/entrainement/exercices/'.$old->getId(), $page->filter($practiced)->attr('href'));
    }

    public function testFormAndCorrectionLinksFollowVisibleCatalogueOrderAndOpenFreshForms(): void
    {
        $this->loginWithoutPurchase();
        $program = $this->program('formation-en-orthographe');
        $section = $this->section($program, 'Module 1', 1);
        $first = $this->exercise($section, 'Les accords', 1);
        $this->exercise($section, 'Brouillon', 2, false);
        $middle = $this->exercise($section, 'Distinguer « c’est » et « s’est »', 3, false);
        $last = $this->exercise($section, 'Distinguer « ça », « sa » et « çà »', 3, false);
        $this->exercise($this->section($program, 'Module 2', 2), 'Autre module', 2);
        $this->em->flush();

        $correct = function (TrainingExercise $exercise, array $neighbors, bool $perfect = false) {
            $page = $this->client->request('GET', '/entrainement/exercices/'.$exercise->getId());
            $form = $page->selectButton('Vérifier mes réponses')->form();
            if ($perfect) {
                $form['form[g_'.bin2hex('g1').']'] = 'réponse secrète';
            }
            $result = $this->client->submit($form);
            self::assertSelectorTextSame('#training-score', ($perfect ? '1' : '0').' réponse juste sur 1');
            foreach ([$page, $result] as $view) {
                $nav = $view->filter('turbo-frame nav');
                self::assertCount($neighbors ? 1 : 0, $nav);
                self::assertSame(array_keys($neighbors), $nav->filter('a')->extract(['rel']));
                foreach ($neighbors as $rel => $neighbor) {
                    $link = $nav->filter('a[rel="'.$rel.'"]');
                    self::assertSame('/entrainement/exercices/'.$neighbor->getId(), $link->attr('href'));
                    self::assertSame(('prev' === $rel ? 'Exercice précédent : ' : 'Exercice suivant : ').$neighbor->getTitle(), $link->attr('aria-label'));
                    self::assertSame('_top', $link->attr('data-turbo-frame'));
                    self::assertSame('false', $link->attr('data-turbo-prefetch'));
                    self::assertSame('GET', $link->link()->getMethod());
                }
            }

            return $result;
        };
        $correct($first, []);
        $this->em->find(TrainingExercise::class, $middle->getId())->setPublished(true);
        $this->em->flush();
        $correct($first, ['next' => $middle]);
        $correct($middle, ['prev' => $first]);

        $this->em->find(TrainingExercise::class, $last->getId())->setPublished(true);
        $this->em->flush();
        $correct($middle, ['prev' => $first, 'next' => $last]);
        $result = $correct($last, ['prev' => $middle], true);
        $page = $this->client->click($result->filter('turbo-frame a[rel="prev"]')->link());
        self::assertRouteSame('app_training_exercise', ['id' => (string) $middle->getId()]);
        self::assertSelectorTextContains('title', $middle->getTitle());
        self::assertSelectorTextSame('h1', $middle->getTitle());
        self::assertSelectorTextSame('.breadcrumb [aria-current="page"]', $middle->getTitle());
        self::assertSelectorExists('turbo-frame form[action="/entrainement/exercices/'.$middle->getId().'"] .training-gap');
        self::assertSelectorNotExists('#training-score');
        $lastForm = $this->client->click($page->filter('form a[rel="next"]')->link());
        self::assertSelectorTextSame('h1', $last->getTitle());
        $this->client->click($lastForm->filter('form a[rel="prev"]')->link());
        self::assertSelectorTextSame('h1', $middle->getTitle());
        self::assertSame(5, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
    }

    public function testPlayCorrectAndRetryWithARealForm(): void
    {
        $user = $this->loginWithoutPurchase();
        $section = $this->section($this->program('formation-en-orthographe'), 'Module 1', 1);
        $source = FillBlanksDocument::read(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json'));
        $exercise = $this->exercise($section, 'Distinguer « a » et « à »', 1);
        $exercise->setSentences($source['sentences']);
        $instruction = $source['instruction']."\n1. Exemple <em>à compléter</em>";
        $exercise->setInstruction($instruction);
        $this->em->flush();

        $module = $this->client->request('GET', '/entrainement/exercices/modules/'.$section->getId());
        self::assertSelectorTextSame('.training-notion', 'a / à');
        self::assertSelectorTextSame('.training-exercise-caption', $exercise->getTitle());
        $page = $this->client->click($module->selectLink($exercise->getTitle())->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', $exercise->getTitle());
        self::assertSame($instruction, $page->filter('.training-instruction')->text(normalizeWhitespace: false));
        self::assertSelectorNotExists('.training-instruction em');
        self::assertSelectorExists('.navbar a.active[href="/entrainement"]');
        self::assertSame(['Entraînement', 'Exercices interactifs', 'Module 1'], $page->filter('main .breadcrumb a')->extract(['_text']));
        self::assertSelectorCount(12, '.training-gap');
        $connection = $this->em->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
        $form = $page->selectButton('Vérifier mes réponses')->form();
        $correctAnswers = [];
        foreach ($source['sentences'] as $i => $sentence) {
            $n = 0;
            foreach ($sentence['segments'] as $part) {
                if (!isset($part['gap'])) {
                    continue;
                }
                $field = $page->filter('[data-gap="'.$part['gap'].'"]');
                self::assertSame('Phrase '.($i + 1).', trou '.++$n, $field->attr('aria-label'));
                self::assertStringNotContainsString($part['explanation'], $page->text());
                $correctAnswers[$field->attr('name')] = $part['answer'];
                $form[$field->attr('name')] = match ($part['gap']) {
                    's2g3' => 'a', 's3g1' => 'à', default => $part['answer'],
                };
            }
        }
        self::assertStringStartsWith('-t-il', $page->filter('[data-gap="s3g2"]')->getNode(0)->nextSibling->textContent);
        $result = $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#training-score', '11 réponses justes sur 12');
        self::assertSelectorCount(1, '.training-error');
        self::assertSelectorTextContains('.training-error[data-gap="s2g3"]', 'Trou 3 · Réponse incorrecte');
        self::assertSelectorCount(5, 'details');
        foreach ($source['sentences'] as $sentence) {
            $number = 0;
            foreach ($sentence['segments'] as $part) {
                if (isset($part['gap'])) {
                    $selector = 'details li[data-gap="'.$part['gap'].'"]';
                    self::assertSelectorTextSame($selector.' strong', sprintf('Réponse %d · %s', ++$number, $part['answer']));
                    self::assertSelectorTextContains($selector, $part['explanation']);
                }
            }
        }
        self::assertSame(0, $result->selectLink('Revoir le cours')->count());
        $this->client->submit($form);
        self::assertSelectorTextSame('#training-score', '11 réponses justes sur 12');
        $this->client->submit($form, $correctAnswers);
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('[role="alert"]', 'Cette copie a déjà été vérifiée');
        $this->client->setServerParameter('HTTP_TURBO_FRAME', 'training-exercise-'.$exercise->getId());
        $retry = $this->client->click($result->selectLink('Refaire l’exercice')->link());
        self::assertSelectorCount(12, '.training-gap');
        self::assertSelectorNotExists('.training-gap[value]:not([value=""])');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
        $perfect = $retry->selectButton('Vérifier mes réponses')->form($correctAnswers);
        $result = $this->client->submit($perfect);
        self::assertSelectorTextSame('#training-score', '12 réponses justes sur 12');
        self::assertSelectorExists('turbo-frame#training-exercise-'.$exercise->getId().' #training-score');
        self::assertSelectorCount(5, 'details');
        $rows = $connection->fetchAllAssociative('SELECT user_id, exercise_id, score, total, submitted_at FROM training_exercise_attempt ORDER BY score');
        self::assertSame([11, 12], array_map('intval', array_column($rows, 'score')));
        foreach ($rows as $row) {
            self::assertSame($user->getId(), (int) $row['user_id']);
            self::assertSame($exercise->getId(), (int) $row['exercise_id']);
            self::assertSame(12, (int) $row['total']);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $row['submitted_at']);
        }
        $again = $this->client->click($result->selectLink('Refaire l’exercice')->link());
        $result = $this->client->submit($again->selectButton('Vérifier mes réponses')->form($correctAnswers));
        self::assertSelectorTextSame('#training-score', '12 réponses justes sur 12');
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt WHERE score = 12 AND total = 12'));
        $again = $this->client->click($result->selectLink('Refaire l’exercice')->link());
        $submitted = $again->selectButton('Vérifier mes réponses')->form($correctAnswers)->getPhpValues();
        unset($submitted['form']['g_'.bin2hex('s2g3')]);
        $this->client->request('POST', $form->getUri(), $submitted);
        self::assertSelectorTextSame('#training-score', '11 réponses justes sur 12');
        self::assertSelectorCount(1, '.training-error');
        self::assertSelectorTextContains('.training-error[data-gap="s2g3"]', 'Trou 3 · Sans réponse');
        $blank = $this->client->request('GET', $form->getUri());
        $this->client->submit($blank->selectButton('Vérifier mes réponses')->form());
        self::assertSelectorTextSame('#training-score', '0 réponse juste sur 12');
        self::assertSelectorCount(12, '.training-error');
        self::assertSelectorTextContains('.training-error[data-gap="s2g3"]', 'Sans réponse');
        self::assertSame(5, (int) $connection->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt WHERE score = 0 AND total = 12'));
        foreach (['lesson', 'quiz_attempt', 'exercice_attempt'] as $table) {
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table));
        }
    }

    public function testModuleOneAcceptsFourKeyboardApostrophesAndShowsEditorialSpelling(): void
    {
        $this->loginWithoutPurchase();
        $section = $this->section($this->program('formation-en-orthographe'), 'Module 1', 1);
        $source = FillBlanksDocument::read(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-ny-et-ni.json'));
        $exercise = $this->exercise($section, $source['title'], 1);
        $exercise->setSentences($source['sentences']);
        $exercise->setInstruction($source['instruction']);
        $this->em->flush();

        $page = $this->client->request('GET', '/entrainement/exercices/'.$exercise->getId());
        self::assertSelectorExists('[data-gap="s4g1"][data-action~="input->training-input#capitalize"]');
        self::assertSelectorNotExists('[data-gap="s1g1"][data-action~="input->training-input#capitalize"]');
        $fields = $page->filter('.training-gap')->extract(['name']);
        $answers = array_combine($fields, ["n'y", 'ni', 'ni', "n'y", 'ni', 'ni', "n'y", 'ni', 'ni', "n'y", 'ni', 'ni']);
        $form = $page->selectButton('Vérifier mes réponses')->form($answers);
        $result = $this->client->submit($form);
        self::assertSelectorTextSame('#training-score', '12 réponses justes sur 12');
        self::assertSame(['n’y', 'Ni', 'ni', 'n’y', 'ni', 'ni', 'N’y', 'ni', 'ni', 'N’y', 'ni', 'ni'],
            $result->filter('.training-phrase strong')->extract(['_text']));

        $retry = $this->client->click($result->selectLink('Refaire l’exercice')->link());
        $answers[$fields[0]] = "n'i";
        $this->client->submit($retry->selectButton('Vérifier mes réponses')->form($answers));
        self::assertSelectorTextSame('#training-score', '11 réponses justes sur 12');
        self::assertSelectorTextContains('.training-error[data-gap="s1g1"]', "Votre réponse : « n'i » — Réponse attendue : « n’y »");
    }

    public function testAnEditedWorksheetMustBeReopenedAndHistoricalTotalsAreKept(): void
    {
        $this->loginWithoutPurchase();
        $section = $this->section($this->program('formation-en-orthographe'), 'Module 1', 1);
        $exercise = $this->exercise($section, 'Révision', 1);
        $source = FillBlanksDocument::read(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json'));
        $exercise->setSentences($source['sentences']);
        $this->em->flush();
        $url = '/entrainement/exercices/'.$exercise->getId();
        $frame = 'training-exercise-'.$exercise->getId();
        $this->client->setServerParameter('HTTP_TURBO_FRAME', $frame);
        $page = $this->client->request('GET', $url);
        $result = $this->client->submit($page->selectButton('Vérifier mes réponses')->form());
        $page = $this->client->click($result->selectLink('Refaire l’exercice')->link());
        $sentences = $source['sentences'];
        array_pop($sentences);
        foreach (['segments', 'answer', 'text'] as $change) {
            $form = $page->selectButton('Vérifier mes réponses')->form();
            if ('answer' === $change) {
                $sentences[0]['segments'][1]['answer'] = 'autre';
            } elseif ('text' === $change) {
                $sentences[0]['segments'][0]['text'] .= ' (modifié)';
            }
            $this->em->find(TrainingExercise::class, $exercise->getId())->setSentences($sentences);
            $this->em->flush();
            $notice = $this->client->submit($form);
            self::assertResponseStatusCodeSame(409);
            self::assertSelectorTextContains('turbo-frame#'.$frame.' [role="alert"]', 'Rouvrez l’exercice');
            self::assertSelectorNotExists('#training-score');
            self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
            $page = $this->client->click($notice->selectLink('Rouvrir l’exercice')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorCount(10, '.training-gap');
        }
        $sentences[0]['segments'][1]['explanation'] = 'Explication révisée par Caro.';
        $this->em->find(TrainingExercise::class, $exercise->getId())->setSentences($sentences);
        $this->em->flush();
        $this->client->submit($page->selectButton('Vérifier mes réponses')->form());
        self::assertSelectorTextSame('#training-score', '0 réponse juste sur 10');
        self::assertSelectorTextContains('details', 'Explication révisée par Caro.');
        self::assertSame([10, 12], array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT total FROM training_exercise_attempt ORDER BY total')));
        $results = $this->client->request('GET', '/entrainement/resultats');
        self::assertResponseIsSuccessful();
        $results = $this->client->click($results->selectLink($section->getName())->link());
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing(['0/12', '0/10'], $results->filter('main article details li strong')->extract(['_text']));
    }

    public function testCopyIdentifiersAreBoundToTheirExerciseAndLearner(): void
    {
        $this->loginWithoutPurchase();
        $section = $this->section($this->program('formation-en-orthographe'), 'Module', 0);
        $one = $this->exercise($section, 'Un', 0);
        $two = $this->exercise($section, 'Deux', 1);
        $otherUser = QuizPlayerFactory::user('autre@example.test')->setRoles([]);
        $this->em->persist($otherUser);
        $this->em->flush();
        $url = '/entrainement/exercices/';
        $page = $this->client->request('GET', $url.$one->getId());
        $token = $page->selectButton('Vérifier mes réponses')->form()['form[submission]']->getValue();
        $page = $this->client->request('GET', $url.$two->getId());
        $this->client->submit($page->selectButton('Vérifier mes réponses')->form(['form[submission]' => $token]));
        self::assertResponseStatusCodeSame(409);
        $this->client->loginUser($otherUser);
        $page = $this->client->request('GET', $url.$one->getId());
        $this->client->submit($page->selectButton('Vérifier mes réponses')->form(['form[submission]' => $token]));
        self::assertResponseStatusCodeSame(409);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
    }

    public function testPlayerRequiresLoginCurrentPublicationAndValidCsrf(): void
    {
        $section = $this->section($this->program('formation-en-orthographe'), 'Module', 0);
        $exercise = $this->exercise($section, 'Exercice', 0);
        $other = $this->exercise($this->section($this->program('autre'), 'Autre', 0), 'Hors programme', 0);
        $this->em->flush();
        $url = '/entrainement/exercices/'.$exercise->getId();
        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, $url);
            self::assertResponseRedirects('http://localhost/login');
        }
        $this->loginWithoutPurchase();
        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, '/entrainement/exercices/'.$other->getId());
            self::assertResponseStatusCodeSame(404);
        }
        $page = $this->client->request('GET', $url);
        self::assertStringNotContainsString('réponse secrète', $this->client->getResponse()->getContent());
        $form = $page->selectButton('Vérifier mes réponses')->form();
        $this->client->request('POST', $url, ['form' => ['_token' => 'invalide']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(403);
        $this->unpublish($exercise);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM training_exercise_attempt'));
    }

    public function testRevisionLinkUsesCoursePublicationAndReadingRights(): void
    {
        $this->loginWithoutPurchase();
        $section = $this->section($this->program('formation-en-orthographe'), 'module', 0);
        $course = (new Courses())->setName('Révision')->setSlug('revision')->setSection($section)->setContentType(CourseContentType::Link);
        $this->em->persist($course);
        $exercise = $this->exercise($section, 'Exercice', 0);
        $exercise->setRevisionCourse($course);
        $this->em->flush();
        foreach ([[false, true, 0], [true, true, 1], [true, false, 0]] as [$free, $published, $links]) {
            $stored = $this->em->find(Courses::class, $course->getId());
            $stored->setIsFree($free)->setIsPublished($published);
            $this->em->flush();
            $page = $this->client->request('GET', '/entrainement/exercices/'.$exercise->getId());
            $result = $this->client->submit($page->selectButton('Vérifier mes réponses')->form());
            self::assertResponseIsSuccessful();
            $link = $result->selectLink('Revoir le cours');
            self::assertCount($links, $link);
            if ($links) {
                self::assertSame('/courses/formation-en-orthographe/module/revision', $link->attr('href'));
            }
        }
    }

    private function loginWithoutPurchase(): User
    {
        $user = QuizPlayerFactory::user('training@example.test')->setRoles([]);
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);

        return $user;
    }

    private function program(string $slug): Program
    {
        $program = (new Program())->setName($slug)->setSlug($slug)->setDescription('Recette')->setPrice(0);
        $this->em->persist($program);

        return $program;
    }

    private function section(Program $program, string $name, int $position): Sections
    {
        $section = (new Sections())->setName($name)->setSlug($name)->setProgram($program)->setPosition($position);
        $this->em->persist($section);

        return $section;
    }

    private function exercise(Sections $section, string $title, int $position, bool $published = true): TrainingExercise
    {
        $exercise = new TrainingExercise();
        $exercise->setSection($section);
        $exercise->setTitle($title);
        $exercise->setInstruction('Consigne secrète');
        $exercise->setSentences([['id' => 's1', 'segments' => [['gap' => 'g1', 'answer' => 'réponse secrète', 'explanation' => 'explication secrète']]]]);
        $exercise->setPosition($position);
        $exercise->setPublished($published);
        $this->em->persist($exercise);

        return $exercise;
    }

    private function unpublish(TrainingExercise $exercise): void
    {
        $stored = $this->em->find(TrainingExercise::class, $exercise->getId());
        self::assertNotNull($stored);
        $stored->setPublished(false);
        $this->em->flush();
    }
}
