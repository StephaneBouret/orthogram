<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Sections;
use App\Entity\User;
use App\Enum\DictationState;
use App\Security\Voter\CourseVoter;
use App\Services\Dictation\DictationJourney;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;

final class DictationJourneyExtension
{
    public function __construct(private readonly DictationJourney $journey, private readonly Security $security, private readonly UrlGeneratorInterface $urls)
    {
    }

    /** @return array{url: string, label: string, closed: bool, resultUrl: ?string}|null */
    #[AsTwigFunction('dictation_journey')]
    public function section(Sections $section): ?array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->security->isGranted(CourseVoter::SECTION_VIEW, $section)) {
            return null;
        }
        $journey = $this->journey->forSection($user, $section);
        if (null === $journey) {
            return null;
        }
        $attempt = $journey['attempt'];
        $state = $attempt?->getState();

        return [
            'url' => null === $attempt ? $this->urls->generate('app_dictation_entry', ['id' => $journey['dictation']->getId()])
                : $this->urls->generate('app_dictation_write', ['id' => $attempt->getId()]),
            'label' => match ($state) {
                null => 'Commencer la dictée',
                DictationState::Writing => 'Poursuivre l’écriture',
                DictationState::SelfCorrection => 'Poursuivre l’autocorrection',
                DictationState::Resuming => 'Poursuivre l’autocorrection',
                default => 'Dictée terminée',
            },
            'closed' => null !== $journey['completed'],
            'resultUrl' => null !== $journey['completed'] && $journey['completed'] !== $attempt
                ? $this->urls->generate('app_dictation_write', ['id' => $journey['completed']->getId()]) : null,
        ];
    }
}
