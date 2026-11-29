<?php

namespace App\Tests\Controller;

use App\Entity\Courses;
use App\Entity\Exercice;
use App\Entity\Program;
use App\Entity\Sections;
use App\Entity\TrainingExercise;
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
        foreach (['/entrainement/exercices', '/entrainement/exercices/modules/12'] as $url) {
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
        self::assertSelectorCount(2, 'article.training-card');
        self::assertSelectorCount(1, 'a.training-card');
        self::assertSelectorTextSame('a.training-card[href="/entrainement/exercices"] h2', 'Exercices interactifs');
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
        self::assertSame(['Premier titre <em>brut</em>', 'À égalité', 'En dernier'], $page->filter('main .list-group-item')->extract(['_text']));
        self::assertSelectorCount(3, 'main .list-group a[href]');
        self::assertSelectorExists('main .list-group a[href="/entrainement/exercices/'.$earlier->getId().'"]');
        self::assertSelectorNotExists('main .list-group :is(button, em, input)');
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
        self::assertCount(2, $page->filter('.list-group-item'));
        $this->unpublish($samePosition);
        $this->unpublish($earlier);
        $page = $this->client->request('GET', $catalogue);
        self::assertSame(['Même position', 'Dernier'], $page->filter('.results-module h2')->extract(['_text']));
        $this->client->click($moduleLink);
        self::assertResponseStatusCodeSame(404);
    }

    public function testPlayCorrectAndRetryWithARealForm(): void
    {
        $this->loginWithoutPurchase();
        $section = $this->section($this->program('formation-en-orthographe'), 'Module 1', 1);
        $source = FillBlanksDocument::read(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json'));
        $exercise = $this->exercise($section, 'Distinguer « a » et « à »', 1);
        $exercise->setSentences($source['sentences']);
        $exercise->setInstruction($source['instruction']);
        $this->em->flush();

        $module = $this->client->request('GET', '/entrainement/exercices/modules/'.$section->getId());
        $page = $this->client->click($module->selectLink($exercise->getTitle())->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', $exercise->getTitle());
        self::assertSelectorTextSame('main .results-muted', $source['instruction']);
        self::assertSelectorExists('.navbar a.active[href="/entrainement"]');
        self::assertSame(['Entraînement', 'Exercices interactifs', 'Module 1'], $page->filter('main .breadcrumb a')->extract(['_text']));
        self::assertSelectorCount(12, '.training-gap');
        $form = $page->selectButton('Vérifier mes réponses')->form();
        foreach ($source['sentences'] as $i => $sentence) {
            $n = 0;
            foreach ($sentence['segments'] as $part) {
                if (!isset($part['gap'])) {
                    continue;
                }
                $field = $page->filter('[data-gap="'.$part['gap'].'"]');
                self::assertSame('Phrase '.($i + 1).', trou '.++$n, $field->attr('aria-label'));
                self::assertStringNotContainsString($part['explanation'], $page->text());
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
            foreach ($sentence['segments'] as $part) {
                if (isset($part['gap'])) {
                    self::assertSelectorTextContains('details li[data-gap="'.$part['gap'].'"]', $part['explanation']);
                }
            }
        }
        self::assertSame(0, $result->selectLink('Revoir le cours')->count());
        $retry = $this->client->click($result->selectLink('Refaire l’exercice')->link());
        self::assertSelectorCount(12, '.training-gap');
        self::assertSelectorNotExists('.training-gap[value]:not([value=""])');
        $form[$page->filter('[data-gap="s2g3"]')->attr('name')] = 'à';
        $this->client->submit($form);
        self::assertSelectorTextSame('#training-score', '12 réponses justes sur 12');
        self::assertSelectorCount(5, 'details');
        $submitted = $form->getPhpValues();
        unset($submitted['form']['g_'.bin2hex('s2g3')]);
        $this->client->request('POST', $form->getUri(), $submitted);
        self::assertSelectorTextSame('#training-score', '11 réponses justes sur 12');
        self::assertSelectorCount(1, '.training-error');
        self::assertSelectorTextContains('.training-error[data-gap="s2g3"]', 'Trou 3 · Sans réponse');
        $this->client->submit($retry->selectButton('Vérifier mes réponses')->form());
        self::assertSelectorTextSame('#training-score', '0 réponse juste sur 12');
        self::assertSelectorCount(12, '.training-error');
        self::assertSelectorTextContains('.training-error[data-gap="s2g3"]', 'Sans réponse');
        foreach (['lesson', 'quiz_attempt', 'exercice_attempt'] as $table) {
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table));
        }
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

    private function loginWithoutPurchase(): void
    {
        $user = QuizPlayerFactory::user('training@example.test')->setRoles([]);
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);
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
