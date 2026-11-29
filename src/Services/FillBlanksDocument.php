<?php

namespace App\Services;

/**
 * @phpstan-type Segment array{text: string}|array{gap: string, answer: string, explanation: string}
 * @phpstan-type Sentence array{id: string, segments: list<Segment>}
 */
final class FillBlanksDocument
{
    public const VERSION = 1;
    public const TYPE = 'fill_blanks';

    /** @return array{title: string, instruction: string, sentences: list<Sentence>} */
    public static function read(string $json): array
    {
        try {
            $document = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('Fichier JSON illisible. '.$error->getMessage(), previous: $error);
        }

        if (!$document instanceof \stdClass || self::VERSION !== ($document->schemaVersion ?? null)) {
            throw new \InvalidArgumentException('La version du document doit être le nombre 1.');
        }
        if (self::TYPE !== ($document->type ?? null)) {
            throw new \InvalidArgumentException('Le type du document doit être « fill_blanks ».');
        }
        if (!self::hasText($document->title ?? null) || mb_strlen($document->title) > 255) {
            throw new \InvalidArgumentException('Le titre est obligatoire et limité à 255 caractères.');
        }
        if (!self::hasText($document->instruction ?? null)) {
            throw new \InvalidArgumentException('La consigne est obligatoire.');
        }

        return [
            'title' => $document->title,
            'instruction' => $document->instruction,
            'sentences' => self::sentences($document->sentences ?? null),
        ];
    }

    /**
     * Validate both the exchange document and the ordered arrays from the editor.
     *
     * @return list<Sentence>
     */
    public static function sentences(mixed $sentences): array
    {
        if (!is_array($sentences) || !array_is_list($sentences) || [] === $sentences) {
            throw new \InvalidArgumentException('L’exercice doit contenir une liste de phrases non vide.');
        }

        $ids = [];
        $result = [];
        foreach ($sentences as $i => $sentence) {
            $location = sprintf('Phrase %d', $i + 1);
            $sentence = (array) $sentence;
            $id = self::identifier($sentence['id'] ?? null, $ids, $location);
            $segments = $sentence['segments'] ?? null;
            if (!is_array($segments) || !array_is_list($segments)) {
                throw new \InvalidArgumentException($location.' — liste de segments attendue.');
            }

            $parts = [];
            $hasGap = false;
            foreach ($segments as $j => $part) {
                $part = (array) $part;
                $where = sprintf('%s, segment %d', $location, $j + 1);
                if (array_key_exists('text', $part)) {
                    if (1 !== count($part) || !is_string($part['text']) || '' === $part['text']) {
                        throw new \InvalidArgumentException($where.' — le segment de texte doit contenir uniquement un texte non vide.');
                    }
                    $parts[] = ['text' => $part['text']];
                    continue;
                }

                $gap = self::identifier($part['gap'] ?? null, $ids, $where.' (trou)');
                $where .= sprintf(' (trou %s)', $gap);
                if (!self::hasText($part['answer'] ?? null)) {
                    throw new \InvalidArgumentException($where.' — réponse manquante.');
                }
                if (!self::hasText($part['explanation'] ?? null)) {
                    throw new \InvalidArgumentException($where.' — explication manquante.');
                }
                if (3 !== count($part)) {
                    throw new \InvalidArgumentException($where.' — champ de trou inconnu.');
                }
                $parts[] = ['gap' => $gap, 'answer' => $part['answer'], 'explanation' => $part['explanation']];
                $hasGap = true;
            }

            if (!$hasGap) {
                throw new \InvalidArgumentException($location.' — ajoutez au moins un trou.');
            }
            $result[] = ['id' => $id, 'segments' => $parts];
        }

        return $result;
    }

    /** @param array<array-key, true> $ids */
    private static function identifier(mixed $id, array &$ids, string $where): string
    {
        if (!self::hasText($id)) {
            throw new \InvalidArgumentException($where.' — identifiant manquant.');
        }
        if (isset($ids[$id])) {
            throw new \InvalidArgumentException(sprintf('%s — identifiant « %s » déjà utilisé.', $where, $id));
        }
        $ids[$id] = true;

        return $id;
    }

    private static function hasText(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match('/\S/u', $value);
    }
}
