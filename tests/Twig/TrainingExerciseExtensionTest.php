<?php

namespace App\Tests\Twig;

use App\Twig\TrainingExerciseExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrainingExerciseExtensionTest extends TestCase
{
    #[DataProvider('titles')]
    public function testNotion(string $title, ?string $revisionTitle, ?string $expected): void
    {
        self::assertSame($expected, (new TrainingExerciseExtension())->notion($title, $revisionTitle));
    }

    /** @return iterable<array{string, ?string, ?string}> */
    public static function titles(): iterable
    {
        yield ['Distinguer « l’un et l’autre » et « l’un ou l’autre »', null, 'l’un et l’autre / l’un ou l’autre'];
        yield ['Les noms féminins en -té, -tié et -tée', null, '-té / -tié / -tée'];
        yield ['Les terminaisons en -er et -ez à l’impératif et à l’infinitif', null, '-er / -ez'];
        yield ['Dites, dîtes et les composés de dire', '« dites » / « dîtes »', 'dites / dîtes'];
        yield ['Les mots et leurs usages', '« a » / « à »', null];
        yield ['Distinguer « près » et « prêt » dans un récit', null, null];
        yield ['a / à', '« a » / « à »', null];
        yield ['Accords et exceptions', null, null];
    }
}
