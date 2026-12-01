<?php

namespace App\Services;

/**
 * @phpstan-import-type Sentence from FillBlanksDocument
 *
 * @phpstan-type InputGap array{gap: string, field: string, initial: bool, number: int}
 * @phpstan-type Mark array{gap: string, number: int, expected: string, entered: string, correct: bool, explanation: string}
 */
final class FillBlanksPlayer
{
    /**
     * @param list<Sentence> $sentences
     *
     * @return list<list<array{text: string}|InputGap>>
     */
    public function worksheet(array $sentences): array
    {
        $rows = [];
        foreach ($sentences as $sentence) {
            $row = [];
            $initial = true;
            $number = 0;
            foreach ($sentence['segments'] as $part) {
                if (isset($part['text'])) {
                    $row[] = ['text' => $part['text']];
                    $initial = $initial && !preg_match('/\S/u', $part['text']);
                    continue;
                }

                // Editorial IDs can contain characters Symfony does not allow in field names.
                $row[] = ['gap' => $part['gap'], 'field' => 'g_'.bin2hex($part['gap']), 'initial' => $initial, 'number' => ++$number];
                $initial = false;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<Sentence>             $sentences
     * @param array<string, string|null> $answers
     *
     * @return array{score: int, total: int, sentences: list<list<array{text: string}|Mark>>}
     */
    public function correct(array $sentences, array $answers): array
    {
        $score = $total = 0;
        $rows = [];
        foreach ($this->worksheet($sentences) as $i => $sentence) {
            $row = [];
            foreach ($sentence as $j => $part) {
                if (isset($part['text'])) {
                    $row[] = $part;
                    continue;
                }

                $gap = $sentences[$i]['segments'][$j];
                $entered = $this->normalize($answers[$part['field']] ?? '', $part['initial']);
                $expected = $this->normalize($gap['answer'], $part['initial']);
                $correct = '' !== $entered && str_replace('’', "'", $entered) === str_replace('’', "'", $expected);
                ++$total;
                $score += (int) $correct;
                $row[] = [
                    'gap' => $part['gap'], 'number' => $part['number'], 'entered' => $entered,
                    'expected' => $expected, 'correct' => $correct, 'explanation' => $gap['explanation'],
                ];
            }
            $rows[] = $row;
        }

        return ['score' => $score, 'total' => $total, 'sentences' => $rows];
    }

    private function normalize(string $value, bool $initial): string
    {
        $value = mb_trim(\Normalizer::normalize($value) ?: $value);
        if ($initial) {
            $value = mb_strtoupper(mb_substr($value, 0, 1)).mb_substr($value, 1);
        }

        return $value;
    }
}
