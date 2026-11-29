<?php

namespace App\Tests\Services;

use App\Services\FillBlanksDocument;
use App\Services\FillBlanksPlayer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FillBlanksPlayerTest extends TestCase
{
    /** @param array<string, string> $changes */
    #[DataProvider('submissions')]
    public function testScoresCarosDocument(array $changes, bool $fill, int $score): void
    {
        $document = FillBlanksDocument::read(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json'));
        $player = new FillBlanksPlayer();
        $answers = [];
        foreach ($document['sentences'] as $sentence) {
            foreach ($sentence['segments'] as $part) {
                if ($fill && isset($part['gap'])) {
                    $answers['g_'.bin2hex($part['gap'])] = $part['answer'];
                }
            }
        }
        foreach ($changes as $gap => $answer) {
            $answers['g_'.bin2hex($gap)] = $answer;
        }
        $result = $player->correct($document['sentences'], $answers);
        self::assertSame(12, $result['total']);
        self::assertSame($score, $result['score']);
    }

    /** @return iterable<string, array{array<string, string>, bool, int}> */
    public static function submissions(): iterable
    {
        yield 'tout juste' => [[], true, 12];
        yield 'aucun champ transmis' => [[], false, 0];
        yield 'une omission' => [['s2g3' => ''], true, 11];
        yield 'erreur du train' => [['s2g3' => 'a'], true, 11];
        yield 'initiale minuscule' => [['s3g1' => 'à'], true, 12];
        yield 'accent composé au clavier' => [['s3g1' => "a\u{0300}"], true, 12];
        yield 'sans accent' => [['s3g1' => 'a'], true, 11];
        yield 'majuscule sans accent' => [['s3g1' => 'A'], true, 11];
        yield 'casse en milieu de phrase' => [['s1g1' => 'A', 's3g2' => 'A'], true, 10];
    }

    public function testLongAnswerAndEditorialIdAreIndependentOfFieldSyntax(): void
    {
        $sentences = [['id' => 'phrase', 'segments' => [
            ['text' => ' '], ['gap' => 'trou[é].1', 'answer' => 'Était', 'explanation' => 'Imparfait.'],
        ]]];
        $player = new FillBlanksPlayer();
        $input = $player->worksheet($sentences)[0][1];
        self::assertArrayNotHasKey('answer', $input);
        self::assertArrayNotHasKey('explanation', $input);
        $result = $player->correct($sentences, [$input['field'] => 'était', 'inconnu' => 'x']);
        self::assertSame(1, $result['total']);
        self::assertSame(1, $result['score']);
        self::assertSame('Était', $result['sentences'][0][1]['entered']);
    }
}
