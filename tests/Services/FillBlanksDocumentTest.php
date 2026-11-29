<?php

namespace App\Tests\Services;

use App\Services\FillBlanksDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FillBlanksDocumentTest extends TestCase
{
    #[DataProvider('invalidDocuments')]
    public function testInvalidDocumentIsRejected(string $json, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        FillBlanksDocument::read($json);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidDocuments(): iterable
    {
        $valid = json_decode(file_get_contents(__DIR__.'/../Fixtures/TrainingExercise/orthogram-module-1-a-et-a.json'), false, flags: JSON_THROW_ON_ERROR);
        yield 'syntaxe' => ['{', 'Fichier JSON illisible'];
        yield 'version' => [json_encode(['schemaVersion' => '1'] + (array) $valid), 'version'];
        yield 'type' => [json_encode(['type' => 'click_words'] + (array) $valid), 'type'];
        yield 'objet au lieu de liste' => [json_encode(['sentences' => (object) $valid->sentences] + (array) $valid), 'liste de phrases'];
        $sentence = $valid->sentences[4];
        $firstSegment = $sentence->segments[0];
        $gap = $sentence->segments[1];
        $gap->answer = '  ';
        yield 'réponse vide' => [json_encode($valid), 'Phrase 5, segment 2 (trou s5g1) — réponse manquante'];
        $gap->answer = 'à';
        $gap->gap = 's1g1';
        yield 'trou dupliqué entre phrases' => [json_encode($valid), 'Phrase 5, segment 2 (trou) — identifiant « s1g1 » déjà utilisé'];
        unset($gap->gap);
        yield 'trou sans identifiant' => [json_encode($valid), 'Phrase 5, segment 2 (trou) — identifiant manquant'];
        $gap->gap = 's5g1';
        $firstSegment->gap = 'autre';
        yield 'texte et trou mélangés' => [json_encode($valid), 'Phrase 5, segment 1'];
        unset($firstSegment->gap);
        $sentence->segments = (object) $sentence->segments;
        yield 'segments non ordonnés' => [json_encode($valid), 'Phrase 5 — liste de segments'];
        $sentence->segments = [$firstSegment];
        yield 'phrase sans trou' => [json_encode($valid), 'Phrase 5 — ajoutez au moins un trou'];
        $sentence->id = 's2';
        yield 'phrase dupliquée' => [json_encode($valid), 'Phrase 5 — identifiant « s2 » déjà utilisé'];
    }
}
