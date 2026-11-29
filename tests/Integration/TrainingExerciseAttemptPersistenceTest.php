<?php

namespace App\Tests\Integration;

use App\Entity\TrainingExercise;
use App\Entity\TrainingExerciseAttempt;
use App\Services\FillBlanksDocument;
use App\Tests\Support\DictationTestDatabase;
use App\Tests\Support\QuizPlayerFactory;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class TrainingExerciseAttemptPersistenceTest extends TestCase
{
    public function testMigrationAndTwoConcurrentPostsOfOneCopy(): void
    {
        $database = new DictationTestDatabase(recipe: 'training_2d');
        $workers = [];
        try {
            $em = $database->manager();
            $connection = $em->getConnection();
            $metadata = $em->getMetadataFactory()->getAllMetadata();
            $schema = new SchemaTool($em);
            $schema->createSchema(array_values(array_filter($metadata, static fn ($m) => TrainingExerciseAttempt::class !== $m->name)));
            [$user, $course] = QuizPlayerFactory::create($em);
            $course->getSection()->getProgram()->setSlug('formation-en-orthographe');
            $exercise = new TrainingExercise();
            $source = FillBlanksDocument::read(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json'));
            $exercise->setSection($course->getSection());
            $exercise->setTitle($source['title']);
            $exercise->setInstruction($source['instruction']);
            $exercise->setSentences($source['sentences']);
            $exercise->setPublished(true);
            $em->persist($exercise);
            $em->flush();
            foreach ([true, false, true] as $up) {
                $database->migration($connection, $up, ['Version20261129180000']);
                self::assertSame($up, $connection->createSchemaManager()->tablesExist(['training_exercise_attempt']));
                self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM training_exercise'));
            }
            self::assertSame([], $schema->getUpdateSchemaSql($metadata));

            $command = [PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__.'/../Support/training_submission_worker.php',
                $database->name, (string) $user->getId(), (string) $exercise->getId()];
            $env = ['DATABASE_URL' => $database->kernelUrl(), 'APP_ENV' => 'test'];
            $open = new Process($command, dirname(__DIR__, 2), $env);
            $open->mustRun();
            $token = trim($open->getOutput());
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.[a-f0-9]{64}$/D', $token);

            $connection->beginTransaction();
            $connection->executeQuery('SELECT id FROM user WHERE id = ? FOR UPDATE', [$user->getId()]);
            for ($i = 0; $i < 2; ++$i) {
                $worker = new Process([...$command, $token], dirname(__DIR__, 2), $env);
                $worker->start();
                $workers[] = $worker;
            }
            // Release only after both HTTP requests have reached the database lock.
            $deadline = microtime(true) + 20;
            do {
                $queries = $connection->fetchAllAssociative('SHOW FULL PROCESSLIST');
                $waiting = array_filter($queries, static fn ($q) => $database->name === $q['db']
                    && str_contains(strtoupper($q['Info'] ?? ''), 'FOR UPDATE'));
                if (2 === count($waiting)) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline && $workers[0]->isRunning() && $workers[1]->isRunning());
            self::assertCount(2, $waiting, implode("\n", array_map(static fn ($w) => $w->getErrorOutput(), $workers)));
            $connection->commit();
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
                self::assertSame('0 réponse juste sur 12', trim($worker->getOutput()));
            }
            $rows = $connection->fetchAllAssociative('SELECT id, user_id, exercise_id, score, total FROM training_exercise_attempt');
            self::assertCount(1, $rows);
            self::assertSame(substr($token, 0, 32), $rows[0]['id']);
            self::assertSame([$user->getId(), $exercise->getId(), 0, 12], array_values(array_map('intval', array_slice($rows[0], 1))));
        } finally {
            if (isset($connection) && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            $database->close();
        }
    }
}
