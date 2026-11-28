<?php

namespace App\Tests\Controller;

use App\Tests\Support\QuizPlayerFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TrainingControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    /** @var array{?string, ?string} */
    private array $previousUrls;

    protected function setUp(): void
    {
        $this->previousUrls = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertTrue($em->getConnection()->getParams()['memory']);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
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
    }

    public function testUserWithoutPurchasesCanOpenTrainingFromResults(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = QuizPlayerFactory::user('training@example.test')->setRoles([]);
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);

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
            $page->filter('main article h2')->extract(['_text']));
        self::assertCount(3, $page->filter('main article [aria-hidden="true"]'));
        self::assertCount(1, $page->filter('main a'));
        self::assertSelectorNotExists('main article :is(a, button, input, select, textarea, summary), main [tabindex], main [role="button"], main [role="link"], main [onclick]');

        $this->client->click($page->filter('.navbar')->selectLink('Mes résultats')->link());
        self::assertResponseIsSuccessful();
        self::assertRouteSame('app_quiz_results');
        self::assertSelectorExists('.navbar a.active[aria-current="page"][href="/mes-resultats"]');
        self::assertSelectorNotExists('.navbar a[href="/entrainement"].active, .navbar a[href="/entrainement"][aria-current]');
    }
}
