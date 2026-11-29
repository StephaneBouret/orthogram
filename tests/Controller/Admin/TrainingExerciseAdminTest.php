<?php

namespace App\Tests\Controller\Admin;

use App\Entity\Program;
use App\Entity\Sections;
use App\Entity\TrainingExercise;
use App\Entity\User;
use App\Tests\Support\QuizPlayerFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class TrainingExerciseAdminTest extends WebTestCase
{
    private const INDEX = '/admin/training-exercise';
    private const FILE = __DIR__.'/../../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json';
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private Sections $module;
    private ?string $envUrl;
    private ?string $serverUrl;

    protected function setUp(): void
    {
        $this->envUrl = $_ENV['DATABASE_URL'] ?? null;
        $this->serverUrl = $_SERVER['DATABASE_URL'] ?? null;
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->catchExceptions(false);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertTrue($this->em->getConnection()->getParams()['memory'] ?? false);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->admin = QuizPlayerFactory::user('recette-trous@example.test');
        $program = (new Program())->setName('Orthogram')->setSlug('orthogram')->setDescription('Recette')->setPrice(0);
        $fundamentals = (new Sections())->setName('Les fondamentaux')->setSlug('fondamentaux')->setProgram($program);
        $this->module = (new Sections())->setName('Module 1')->setSlug('module-un')->setProgram($program)->setPosition(6);
        foreach ([$this->admin, $program, $fundamentals, $this->module] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
        parent::tearDown();
        if (null === $this->envUrl) {
            unset($_ENV['DATABASE_URL']);
        } else {
            $_ENV['DATABASE_URL'] = $this->envUrl;
        }
        if (null === $this->serverUrl) {
            unset($_SERVER['DATABASE_URL']);
        } else {
            $_SERVER['DATABASE_URL'] = $this->serverUrl;
        }
    }

    public function testImportPreviewEditReloadAndPublish(): void
    {
        $this->client->loginUser($this->admin);
        $dashboard = $this->client->request('GET', '/admin/program');
        $index = $this->client->click($dashboard->selectLink('Exercices à trous')->link());
        $import = $this->client->click($index->selectLink('Importer un fichier')->link());
        $this->upload($import, self::FILE);
        self::assertResponseRedirects();
        $preview = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $source = json_decode(file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        $exercise = $this->stored();
        self::assertSame($this->module->getId(), $exercise->getSection()->getId());
        self::assertNull($exercise->getRevisionCourse());
        self::assertFalse($exercise->isPublished());
        self::assertSelectorTextContains('.content-body', 'Brouillon');
        self::assertSame($source['title'], $exercise->getTitle());
        self::assertSame($source['instruction'], $exercise->getInstruction());
        self::assertSame($source['sentences'], $exercise->getSentences());
        self::assertCount(5, $preview->filter('[data-sentence]'));
        foreach ($source['sentences'] as $i => $sentence) {
            $row = $preview->filter('[data-sentence="'.$sentence['id'].'"]');
            $gaps = $row->filter('.training-blanks [data-gap]');
            self::assertCount([2, 3, 2, 3, 2][$i], $gaps);
            $corrected = '';
            $n = 0;
            foreach ($sentence['segments'] as $part) {
                $corrected .= $part['text'] ?? $part['answer'];
                if (isset($part['gap'])) {
                    self::assertSame($part['gap'], $gaps->eq($n++)->attr('data-gap'));
                    $entry = $row->filter('li[data-gap="'.$part['gap'].'"]');
                    self::assertSame($part['answer'], $entry->filter('strong')->text(null, false));
                    self::assertSame($part['explanation'], $entry->filter('span')->text(null, false));
                }
            }
            self::assertSame($corrected, $row->filter('.training-correction')->text(null, false));
        }

        $edit = $this->client->click($preview->filter('a.action-edit')->link());
        $form = $edit->filter('form[name="TrainingExercise"]')->form();
        $field = 'TrainingExercise[sentences][1][segments][5][explanation]';
        self::assertSame($source['sentences'][1]['segments'][5]['explanation'], $form[$field]->getValue());
        $newExplanation = 'Recette du second « à » : <em>lieu</em>.';
        $form[$field] = $newExplanation;
        $this->client->submit($form);
        self::assertResponseRedirects();
        $url = self::INDEX.'/'.$exercise->getId();
        $reload = $this->client->request('GET', $url.'/edit')->filter('form[name="TrainingExercise"]')->form();
        self::assertSame($newExplanation, $reload[$field]->getValue());
        self::assertSame($source['sentences'][1]['segments'][3]['explanation'], $reload['TrainingExercise[sentences][1][segments][3][explanation]']->getValue());
        $source['sentences'][1]['segments'][5]['explanation'] = $newExplanation;
        self::assertSame($source['sentences'], $this->stored()->getSentences());
        $this->client->request('GET', $url);
        self::assertSelectorTextContains('li[data-gap="s2g3"]', $newExplanation);
        self::assertSelectorNotExists('li[data-gap="s2g3"] em');

        $reload['TrainingExercise[published]'] = '1';
        $this->client->submit($reload);
        self::assertResponseRedirects();
        self::assertTrue($this->stored()->isPublished());
    }

    public function testInvalidReplacementLeavesOriginalIntact(): void
    {
        $this->client->loginUser($this->admin);
        $this->upload($this->client->request('GET', self::INDEX.'/importer'), self::FILE);
        $preview = $this->client->followRedirect();
        $replace = $this->client->click($preview->selectLink('Réimporter un fichier')->link());
        $source = json_decode(file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        $invalid = $source;
        $invalid['title'] = 'Titre de remplacement';
        unset($invalid['sentences'][4]['segments'][3]['explanation']);
        $temp = tempnam(sys_get_temp_dir(), 'fill-blanks-');
        try {
            file_put_contents($temp, json_encode($invalid, JSON_THROW_ON_ERROR));
            $this->upload($replace, $temp);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.invalid-feedback', 'Phrase 5, segment 4 (trou s5g2) — explication manquante.');
        } finally {
            unlink($temp);
        }
        $exercise = $this->stored();
        self::assertSame($source['title'], $exercise->getTitle());
        self::assertSame($source['sentences'], $exercise->getSentences());
    }

    public function testEditorRejectsAnEmptyExplanationWithoutLosingTheSavedPhrase(): void
    {
        $this->client->loginUser($this->admin);
        $this->upload($this->client->request('GET', self::INDEX.'/importer'), self::FILE);
        $preview = $this->client->followRedirect();
        $before = $this->stored()->getSentences();
        $edit = $this->client->click($preview->filter('a.action-edit')->link());
        $form = $edit->filter('form[name="TrainingExercise"]')->form();
        $form['TrainingExercise[sentences][1][segments][5][explanation]'] = '   ';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="TrainingExercise"]', 'Phrase 2, segment 6 (trou s2g3) — explication manquante.');
        self::assertSame($before, $this->stored()->getSentences());
    }

    public function testAnonymousAndLearnerCannotAccessAdministration(): void
    {
        $this->client->catchExceptions(true);
        $this->client->request('GET', self::INDEX.'/importer');
        self::assertResponseRedirects('/login');
        $this->admin->setRoles(['ROLE_USER']);
        $this->em->flush();
        $this->client->loginUser($this->admin);
        foreach ([self::INDEX, self::INDEX.'/new', self::INDEX.'/importer', self::INDEX.'/1/edit', self::INDEX.'/1', self::INDEX.'/1/reimporter'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, $this->em->getRepository(TrainingExercise::class)->count([]));
    }

    private function upload(Crawler $page, string $file): void
    {
        $form = $page->selectButton('Importer et prévisualiser')->form();
        $section = $page->filter('select option')->reduce(static fn (Crawler $choice) => 'Orthogram - Module 1' === $choice->text());
        $value = $section->attr('value');
        self::assertNotNull($value);
        $form['form[section]'] = $value;
        $form['form[document]'] = $file;
        $this->client->submit($form);
    }

    private function stored(): TrainingExercise
    {
        $this->em->clear();
        $all = $this->em->getRepository(TrainingExercise::class)->findAll();
        self::assertCount(1, $all);

        return $all[0];
    }
}
