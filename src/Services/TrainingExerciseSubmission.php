<?php

namespace App\Services;

use App\Entity\TrainingExercise;
use App\Entity\TrainingExerciseAttempt;
use App\Entity\User;
use App\Repository\TrainingExerciseRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @phpstan-import-type Mark from FillBlanksPlayer */
final readonly class TrainingExerciseSubmission
{
    public function __construct(
        private EntityManagerInterface $em,
        private TrainingExerciseRepository $exercises,
        private FillBlanksPlayer $player,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    public function open(User $user, TrainingExercise $exercise): string
    {
        return $this->sign(bin2hex(random_bytes(16)), $user, $exercise);
    }

    /**
     * @param array<string, string|null> $answers
     *
     * @return array{score: int, total: int, sentences: list<list<array{text: string}|Mark>>}
     */
    public function submit(User $user, string $exerciseId, string $token, array $answers): array
    {
        return $this->em->getConnection()->transactional(function () use ($user, $exerciseId, $token, $answers): array {
            // Serialize submissions by this learner; keep the published worksheet stable until commit.
            $this->em->lock($user, LockMode::PESSIMISTIC_WRITE);
            $exercise = $this->exercises->publishedExercise($exerciseId, lockForGrading: true)
                ?? throw new NotFoundHttpException('Exercice introuvable.');
            $id = substr($token, 0, 32);
            if (!ctype_xdigit($id) || 32 !== strlen($id) || !hash_equals($this->sign($id, $user, $exercise), $token)) {
                throw new ConflictHttpException('Cette copie ne correspond plus à la version actuelle de l’exercice. Rouvrez l’exercice pour répondre au nouvel énoncé.');
            }

            $result = $this->player->correct($exercise->getSentences(), $answers);
            $attempt = $this->em->find(TrainingExerciseAttempt::class, $id);
            if (null === $attempt) {
                $this->em->persist(new TrainingExerciseAttempt($id, $user, $exercise, $result['score'], $result['total']));
                $this->em->flush();
            } elseif ($result['score'] !== $attempt->getScore()) {
                throw new ConflictHttpException('Cette copie a déjà été vérifiée. Rouvrez l’exercice pour faire une nouvelle tentative.');
            }

            return $result;
        });
    }

    private function sign(string $id, User $user, TrainingExercise $exercise): string
    {
        $document = [$id, $user->getId(), $exercise->getId(), $exercise->getTitle(), $exercise->getInstruction()];
        foreach ($exercise->getSentences() as $sentence) {
            $segments = [];
            foreach ($sentence['segments'] as $part) {
                $segments[] = isset($part['text']) ? [$part['text']] : [$part['gap'], $part['answer']];
            }
            $document[] = [$sentence['id'], $segments];
        }

        return $id.'.'.hash_hmac('sha256', json_encode($document, JSON_THROW_ON_ERROR), $this->secret);
    }
}
