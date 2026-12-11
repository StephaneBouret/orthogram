<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\DictationAttempt;
use App\Enum\DictationAction;
use App\Tests\Support\DictationFactory;
use App\Tests\Support\DictationTestDatabase;
use PHPUnit\Framework\TestCase;

final class DictationHistoryMigrationTest extends TestCase
{
    public function testConversionPreservesHistoricalCopiesDatesAndEditedDrafts(): void
    {
        $database = new DictationTestDatabase();
        try {
            $database->install(historicalAttempts: true);
            $em = $database->manager();
            $db = $em->getConnection();
            $summary = json_encode(['contractVersion' => 'orthogram-dictation-v1', 'referenceWordCount' => 3,
                'copyWordCount' => 1, 'score' => 12.3, 'noErrors' => false, 'lexicalErrorCount' => 2, 'punctuationErrorCount' => 0], JSON_THROW_ON_ERROR);
            $rows = [];
            foreach ($this->historicalCopies() as [$state, $draft, $expected]) {
                [$user, $dictation, $version] = DictationFactory::create($em);
                $closed = !in_array($state, ['writing', 'self_correction'], true);
                $resumed = in_array($state, ['resuming', 'reviewing', 'completed'], true);
                $db->insert('dictation_attempt', [
                    'user_id' => $user->getId(), 'dictation_id' => $dictation->getId(), 'version_id' => $version->getId(),
                    'state' => $state, 'draft' => $draft, 'revision' => 6, 'receipts' => '{}', 'late_passage' => 0,
                    'created_at' => '2025-01-01 10:00:00', 'updated_at' => '2025-01-04 10:00:00',
                    'initial_copy' => 'writing' === $state ? null : 'Erreur.',
                    'initial_result' => 'writing' === $state ? null : $summary,
                    'closed_at' => $closed ? '2025-01-02 10:00:00' : null,
                    'resumed_at' => $resumed ? '2025-01-03 10:00:00' : null,
                    'finalized_at' => 'completed' === $state ? '2025-01-04 10:00:00' : null,
                    'final_copy' => 'completed' === $state ? 'Finale.' : null,
                    'final_result' => 'completed' === $state ? str_replace('12.3', '45.6', $summary) : null,
                ]);
                $rows[] = [(int) $db->lastInsertId(), $user, $state, $draft, $expected];
            }
            $database->migration($db, true, ['Version20261211090000']);
            $first = $db->fetchAllAssociative('SELECT * FROM dictation_attempt ORDER BY id');
            $database->migration($db, true, ['Version20261211090000']);
            self::assertSame($first, $db->fetchAllAssociative('SELECT * FROM dictation_attempt ORDER BY id'));
            $database->migration($db, true, ['Version20261211100000']);
            $workflow = DictationFactory::service($em);
            foreach ($rows as [$id, $user, $oldState, $draft, $expected]) {
                $attempt = $em->find(DictationAttempt::class, $id);
                self::assertSame($expected, $attempt->getState()->value);
                self::assertSame($oldState === $expected ? 6 : 7, $attempt->getRevision());
                self::assertSame($draft, $attempt->getDraft());
                self::assertSame(1, $attempt->getNumber());
                if ('completed' === $expected) {
                    $view = $workflow->state($user, $id, true);
                    self::assertSame('completed' === $oldState ? 'Finale.' : 'Erreur.', $view['finalCopy']);
                    self::assertSame('completed' === $oldState ? 45.6 : 12.3, $view['finalResult']['score']);
                    self::assertNotEmpty($view['issues']);
                    self::assertSame(match ($oldState) {
                        'completed' => '2025-01-04', 'awaiting_courses' => '2025-01-02', default => '2025-01-03',
                    }, substr($attempt->dates()['finalizedAt'], 0, 10));
                } elseif ('resuming' === $expected) {
                    $view = $workflow->state($user, $id, true);
                    self::assertArrayNotHasKey('canonicalText', $view);
                    self::assertSame($draft, $view['draft']);
                    $submitted = '' === $draft ? '' : 'L’école ouvre.';
                    $final = $workflow->transition($user, $id, DictationAction::Finalize, 6, $submitted, true);
                    self::assertSame($submitted, $final['finalCopy']);
                    self::assertSame('completed', $final['state']);
                    self::assertSame('' !== $draft, $final['finalResult']['noErrors']);
                }
            }
        } finally {
            $database->close();
        }
    }

    /** @return list<array{string, string, string}> */
    private function historicalCopies(): array
    {
        return [
            ['writing', '', 'writing'], ['self_correction', 'Brouillon', 'self_correction'],
            ['awaiting_courses', 'Erreur.', 'completed'], ['reviewing', 'Erreur.', 'completed'],
            ['resuming', 'Erreur.', 'completed'], ['resuming', '', 'resuming'],
            ['resuming', "Erreur.\r\n", 'resuming'], ['completed', 'Finale.', 'completed'],
        ];
    }
}
