<?php

namespace App\Tests\Controller\Admin;

use App\Entity\Program;
use App\Entity\Sections;
use App\Entity\TrainingExercise;
use App\Entity\User;
use App\Tests\Support\QuizPlayerFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $program = (new Program())->setName('Orthogram')->setSlug('formation-en-orthographe')->setDescription('Recette')->setPrice(0);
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
        self::assertSame(1, $exercise->getPosition());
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

    public function testImportAndManualCreationAppendInTheSelectedSection(): void
    {
        $this->client->loginUser($this->admin);
        foreach ([3, 1, 2] as $position) {
            $this->seedExercise($position, true);
        }
        $this->em->flush();
        $this->upload($this->client->request('GET', self::INDEX.'/importer'), self::FILE);
        self::assertResponseRedirects();
        $preview = $this->client->followRedirect();
        $edit = $this->client->click($preview->filter('a.action-edit')->link());
        $form = $edit->filter('form[name="TrainingExercise"]')->form();
        self::assertSame('4', $form['TrainingExercise[position]']->getValue());
        $title = $form['TrainingExercise[title]']->getValue();
        $form['TrainingExercise[published]'] = '1';
        $this->client->submit($form);
        self::assertResponseRedirects();

        $list = $this->client->request('GET', '/entrainement/exercices/modules/'.$this->module->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Exercice 1', 'Exercice 2', 'Exercice 3', $title],
            $list->filter('.training-module-exercises li a span:last-child')->each(static fn (Crawler $span) => $span->text()));

        $other = $this->em->getRepository(Sections::class)->findOneBy(['slug' => 'fondamentaux']);
        foreach ([[$this->module, 5], [$other, 1]] as [$section, $expected]) {
            $form = $this->client->request('GET', self::INDEX.'/new')->filter('form[name="TrainingExercise"]')->form();
            self::assertFalse($form->has('TrainingExercise[position]'));
            $values = $form->getPhpValues();
            $title = 'Création dans '.$section->getName();
            $values['TrainingExercise'] = array_replace($values['TrainingExercise'], [
                'title' => $title, 'instruction' => 'Complétez.', 'section' => $section->getId(),
                'sentences' => [['segments' => [['kind' => 'gap', 'answer' => 'a', 'explanation' => 'Verbe avoir.']]]],
            ]);
            $this->client->request('POST', $form->getUri(), $values);
            self::assertResponseRedirects();
            $this->em->clear();
            $exercise = $this->em->getRepository(TrainingExercise::class)->findOneBy(['title' => $title]);
            self::assertSame($section->getId(), $exercise->getSection()->getId());
            self::assertSame($expected, $exercise->getPosition());
        }
    }

    public function testReplacementKeepsHistoricalPositionsAndAppendsOnSectionChange(): void
    {
        $this->client->loginUser($this->admin);
        $this->seedExercise(1, true);
        $this->seedExercise(4, false);
        $this->em->flush();
        $this->upload($this->client->request('GET', self::INDEX.'/importer'), self::FILE);
        self::assertResponseRedirects();
        $preview = $this->client->followRedirect();
        $editUrl = $preview->filter('a.action-edit')->link()->getUri();
        $replaceUrl = $preview->selectLink('Réimporter un fichier')->link()->getUri();
        $other = $this->em->getRepository(Sections::class)->findOneBy(['slug' => 'fondamentaux']);
        $this->upload($this->client->request('GET', self::INDEX.'/importer'), self::FILE, $other);
        self::assertResponseRedirects();

        $formSelector = 'form[name="TrainingExercise"]';
        $form = $this->client->request('GET', $editUrl)->filter($formSelector)->form();
        self::assertSame('5', $form['TrainingExercise[position]']->getValue());
        $id = $this->em->getRepository(TrainingExercise::class)->findOneBy(['section' => $this->module, 'position' => 5])->getId();
        foreach ([8, 0] as $historicalPosition) {
            $this->em->find(TrainingExercise::class, $id)->setPosition($historicalPosition);
            $this->em->flush();
            $this->em->clear();
            $this->upload($this->client->request('GET', $replaceUrl), self::FILE);
            self::assertResponseRedirects();
            $this->em->clear();
            $form = $this->client->request('GET', $editUrl)->filter($formSelector)->form();
            self::assertSame((string) $historicalPosition, $form['TrainingExercise[position]']->getValue());
        }

        $this->upload($this->client->request('GET', $replaceUrl), self::FILE, $other);
        self::assertResponseRedirects();
        $this->em->clear();
        $form = $this->client->request('GET', $editUrl)->filter($formSelector)->form();
        self::assertSame((string) $other->getId(), $form['TrainingExercise[section]']->getValue());
        self::assertSame('2', $form['TrainingExercise[position]']->getValue());
        $remaining = $this->em->getRepository(TrainingExercise::class)->findBy(['section' => $this->module->getId()], ['position' => 'ASC']);
        self::assertSame([1, 4], array_map(static fn (TrainingExercise $e) => $e->getPosition(), $remaining));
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

    public static function moduleOnePositions(): iterable
    {
        yield 'déplacement depuis la fin' => [4];
        yield 'doublon déjà enregistré en 1' => [1];
    }

    #[DataProvider('moduleOnePositions')]
    public function testModuleOneRankChangesThroughEditForm(int $startingPosition): void
    {
        $this->client->loginUser($this->admin);
        $titles = [
            'Les noms féminins en -té, -tié et -tée', 'Distinguer « a » et « à »',
            'Distinguer « n’y » et « ni »', 'Distinguer « c’est » et « s’est »', 'Les terminaisons en -er et -ez',
        ];
        foreach (array_slice($titles, 0, 4) as $position => $title) {
            $this->seedExercise($position, true)->setTitle($title);
        }
        $moved = $this->seedExercise($startingPosition, true);
        $moved->setTitle($titles[4]);
        $other = $this->em->getRepository(Sections::class)->findOneBy(['slug' => 'fondamentaux']);
        foreach ([2, 9] as $position) {
            $this->seedExercise($position, false)->setSection($other);
        }
        $this->em->flush();

        $this->editExercise($moved, ['position' => '1']);
        $this->assertModuleOrder([0, 1, 2, 3, 4], [$titles[0], $titles[4], $titles[1], $titles[2], $titles[3]]);
        $this->assertExerciseNeighbors($moved, ['Exercice précédent : '.$titles[0], 'Exercice suivant : '.$titles[1]]);
        $this->editExercise($moved, ['position' => '4']);
        $this->assertModuleOrder([0, 1, 2, 3, 4], $titles);
        $this->assertExerciseNeighbors($moved, ['Exercice précédent : '.$titles[3]]);
        self::assertSame([2, 9], $this->em->getConnection()->fetchFirstColumn(
            'SELECT position FROM training_exercise WHERE section_id = ? ORDER BY position', [$other->getId()]));
    }

    public function testOneBasedReorderIncludesDraftsAndTitleEditPreservesGaps(): void
    {
        $this->client->loginUser($this->admin);
        $this->seedExercise(1, true);
        $draft = $this->seedExercise(2, false);
        $moved = $this->seedExercise(3, true);
        $this->em->flush();
        $this->editExercise($moved, ['position' => '1']);
        $this->assertModuleOrder([1, 2, 3], ['Exercice 3', 'Exercice 1', 'Exercice 2'], ['Exercice 3', 'Exercice 1']);

        $this->em->find(TrainingExercise::class, $draft->getId())->setPosition(7);
        $this->em->flush();
        $this->editExercise($moved, ['title' => 'Titre corrigé']);
        $this->assertModuleOrder([1, 2, 7], ['Titre corrigé', 'Exercice 1', 'Exercice 2'], ['Titre corrigé', 'Exercice 1']);
    }

    public function testEditMovesTheOnlyZeroToAOneBasedSection(): void
    {
        $this->client->loginUser($this->admin);
        $moved = $this->seedExercise(0, true);
        $this->seedExercise(1, true);
        $this->seedExercise(2, true);
        $other = $this->em->getRepository(Sections::class)->findOneBy(['slug' => 'fondamentaux']);
        $this->seedExercise(1, false)->setSection($other);
        $this->em->flush();

        $this->editExercise($moved, ['section' => (string) $other->getId(), 'position' => '0']);
        $this->assertModuleOrder([0, 1], ['Exercice 1', 'Exercice 2']);
        $destination = $this->em->getRepository(TrainingExercise::class)->findBy(['section' => $other], ['position' => 'ASC']);
        self::assertSame([1, 2], array_map(static fn (TrainingExercise $e) => $e->getPosition(), $destination));
        self::assertSame($moved->getId(), $destination[0]->getId());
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

    /** @param array<string, string> $changes */
    private function editExercise(TrainingExercise $exercise, array $changes): void
    {
        $form = $this->client->request('GET', self::INDEX.'/'.$exercise->getId().'/edit')->filter('form[name="TrainingExercise"]')->form();
        foreach ($changes as $field => $value) {
            $form['TrainingExercise['.$field.']'] = $value;
        }
        $this->client->submit($form);
        self::assertResponseRedirects();
    }

    /** @param list<int> $positions
     *  @param list<string> $titles
     *  @param list<string>|null $publishedTitles
     */
    private function assertModuleOrder(array $positions, array $titles, ?array $publishedTitles = null): void
    {
        $this->em->clear();
        $rows = $this->em->getRepository(TrainingExercise::class)->findBy(['section' => $this->module->getId()], ['position' => 'ASC', 'id' => 'ASC']);
        self::assertSame($positions, array_map(static fn (TrainingExercise $e) => $e->getPosition(), $rows));
        self::assertSame($titles, array_map(static fn (TrainingExercise $e) => $e->getTitle(), $rows));
        $list = $this->client->request('GET', '/entrainement/exercices/modules/'.$this->module->getId());
        self::assertResponseIsSuccessful();
        self::assertSame($publishedTitles ?? $titles, $list->filter('.training-module-exercises li a > span:last-child')->each(static fn (Crawler $span) => $span->text()));
    }

    /** @param list<string> $labels */
    private function assertExerciseNeighbors(TrainingExercise $exercise, array $labels): void
    {
        $page = $this->client->request('GET', '/entrainement/exercices/'.$exercise->getId());
        self::assertSame($labels, $page->filter('turbo-frame form nav a')->extract(['aria-label']));
        $result = $this->client->submit($page->selectButton('Vérifier mes réponses')->form());
        self::assertResponseIsSuccessful();
        self::assertSame($labels, $result->filter('turbo-frame nav a')->extract(['aria-label']));
    }

    private function seedExercise(int $position, bool $published): TrainingExercise
    {
        $exercise = new TrainingExercise();
        $exercise->setTitle('Exercice '.$position);
        $exercise->setInstruction('Complétez la phrase.');
        $exercise->setSentences([['id' => 's1', 'segments' => [['gap' => 'g1', 'answer' => 'a', 'explanation' => 'Verbe avoir.']]]]);
        $exercise->setSection($this->module);
        $exercise->setPosition($position);
        $exercise->setPublished($published);
        $this->em->persist($exercise);

        return $exercise;
    }

    private function upload(Crawler $page, string $file, ?Sections $section = null): void
    {
        $form = $page->selectButton('Importer et prévisualiser')->form();
        $label = $section?->getAdminLabel() ?? 'Orthogram - Module 1';
        $choice = $page->filter('select option')->reduce(static fn (Crawler $choice) => $label === $choice->text());
        $value = $choice->attr('value');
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
