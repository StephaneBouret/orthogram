<?php

namespace App\Twig;

use Twig\Attribute\AsTwigFilter;

final class TrainingExerciseExtension
{
    #[AsTwigFilter('exercise_notion')]
    public function notion(string $title, ?string $revisionTitle): ?string
    {
        // Only shorten explicit lists. A conjunction inside a quoted form is content.
        $quoted = '«\s*([^«»]+?)\s*»';
        if (preg_match('/^Distinguer\s+'.$quoted.'(?:(?:\s*,\s*|\s+et\s+)'.$quoted.')+$/uD', $title)) {
            preg_match_all('/'.$quoted.'/u', $title, $forms);

            return implode(' / ', $forms[1]);
        }

        $suffix = '-[\p{L}\p{M}]+';
        if (preg_match('/\sen\s+('.$suffix.'(?:(?:\s*,\s*|\s+et\s+)'.$suffix.')+)(?:\s+à\s+[^-]+)?$/uD', $title, $list)) {
            preg_match_all('/'.$suffix.'/u', $list[1], $forms);

            return implode(' / ', $forms[0]);
        }

        // Some revision courses are named solely after the alternatives (e.g. « dites » / « dîtes »).
        if (null !== $revisionTitle && preg_match('~^'.$quoted.'(?:\s*/\s*'.$quoted.')+$~uD', $revisionTitle)) {
            preg_match_all('/'.$quoted.'/u', $revisionTitle, $forms);
            foreach ($forms[1] as $form) {
                if (!preg_match('/(?<![\p{L}\p{M}])'.preg_quote($form, '/').'(?![\p{L}\p{M}])/iu', $title)) {
                    return null;
                }
            }

            $notion = implode(' / ', $forms[1]);

            return $notion === $title ? null : $notion;
        }

        return null;
    }
}
