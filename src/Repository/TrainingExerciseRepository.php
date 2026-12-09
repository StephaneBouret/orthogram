<?php

namespace App\Repository;

use App\Entity\Sections;
use App\Entity\TrainingExercise;
use App\Entity\TrainingExerciseAttempt;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** @extends ServiceEntityRepository<TrainingExercise> */
final class TrainingExerciseRepository extends ServiceEntityRepository
{
    private const PROGRAM_SLUG = 'formation-en-orthographe';
    private const ACCESSIBLE = 'p.slug = :program AND e.published = true';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrainingExercise::class);
    }

    public function saveInSection(TrainingExercise $exercise, Sections $section): void
    {
        $this->getEntityManager()->wrapInTransaction(function (EntityManagerInterface $em) use ($exercise, $section): void {
            $original = $this->lockExerciseSections($exercise, $section);
            if (null === $original || $original['section']->getId() !== $section->getId()) {
                $exercise->setPosition($this->getNextPositionForSection($section));
            }

            $exercise->setSection($section);
            $em->persist($exercise);
        });
    }

    public function saveEditedExercise(TrainingExercise $exercise): void
    {
        $section = $exercise->getSection();
        \assert(null !== $section);
        $this->getEntityManager()->wrapInTransaction(function () use ($exercise, $section): void {
            $original = $this->lockExerciseSections($exercise, $section);
            \assert(null !== $original);
            $sameSection = $original['section']->getId() === $section->getId();
            if ($sameSection && $original['position'] === $exercise->getPosition()
                && 1 === $this->count(['section' => $section, 'position' => $original['position']])) {
                return; // A content edit keeps the existing ranks, including gaps.
            }

            if (!$sameSection) {
                $this->reorderSection($original['section'], $exercise, $original['position']);
            }
            $this->reorderSection($section, $exercise, $sameSection ? $original['position'] : null);
        });
    }

    /** @return array{section: Sections, position: int}|null */
    private function lockExerciseSections(TrainingExercise $exercise, Sections $destination): ?array
    {
        $em = $this->getEntityManager();
        $original = $em->getUnitOfWork()->getOriginalEntityData($exercise);
        $sections = [$destination->getId() => $destination];
        if (isset($original['section'])) {
            $sections[$original['section']->getId()] = $original['section'];
        }
        // Opposite moves take the same locks in the same order, even for an empty section.
        ksort($sections);
        foreach ($sections as $section) {
            $em->lock($section, LockMode::PESSIMISTIC_WRITE);
        }
        if (null === $exercise->getId()) {
            return null;
        }

        // EasyAdmin bound the form before taking the locks. A concurrent change
        // to this exercise's rank or section would invalidate that starting point.
        if (0 === $this->count(['id' => $exercise->getId(), 'section' => $original['section'], 'position' => $original['position']])) {
            throw new ConflictHttpException('La position de cet exercice a changé. Rechargez le formulaire.');
        }

        return ['section' => $original['section'], 'position' => $original['position']];
    }

    private function reorderSection(Sections $section, TrainingExercise $edited, ?int $oldPosition): void
    {
        $others = $this->createQueryBuilder('e')
            ->where('e.section = :section AND e.id != :edited')
            ->setParameter('section', $section)->setParameter('edited', $edited->getId())
            ->orderBy('e.position', 'ASC')->addOrderBy('e.id', 'ASC')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        // The edited row may itself have held the section's only zero.
        $first = 0 === $oldPosition || 0 === ($others[0] ?? null)?->getPosition() ? 0 : 1;
        if ($edited->getSection()?->getId() === $section->getId()) {
            $index = max(0, min($edited->getPosition() - $first, count($others)));
            array_splice($others, $index, 0, [$edited]);
        }
        foreach ($others as $index => $exercise) {
            $exercise->setPosition($first + $index);
        }
    }

    private function getNextPositionForSection(Sections $section): int
    {
        $maxPosition = $this->createQueryBuilder('e')
            ->select('MAX(e.position)')
            ->where('e.section = :section')
            ->setParameter('section', $section)
            ->getQuery()->getSingleScalarResult();

        return (int) $maxPosition + 1;
    }

    /** @return list<array{id: int, name: string, total: int}> */
    public function publishedModules(): array
    {
        return $this->publishedInProgram()
            ->select('s.id, s.name, COUNT(e.id) AS total')
            ->groupBy('s.id, s.name, s.position')
            ->orderBy('s.position', 'ASC')->addOrderBy('s.id', 'ASC')
            ->getQuery()->getArrayResult();
    }

    /** @return list<array{id: int, sectionName: string, title: string, revisionTitle: ?string, practiced: int}> */
    public function publishedTitles(string $sectionId, User $user): array
    {
        $attempt = 'SELECT a.id FROM '.TrainingExerciseAttempt::class.' a WHERE a.exercise = e AND a.user = :user';

        return $this->publishedInSection($sectionId)
            ->leftJoin('e.revisionCourse', 'revision')
            ->select('e.id, s.name AS sectionName, e.title, revision.name AS revisionTitle')
            ->addSelect('CASE WHEN EXISTS ('.$attempt.') THEN 1 ELSE 0 END AS practiced')
            ->setParameter('user', $user)
            ->getQuery()->getArrayResult();
    }

    /** @return array{prev?: array{id: int, title: string}, next?: array{id: int, title: string}} */
    public function publishedNeighbors(TrainingExercise $exercise): array
    {
        $sectionId = $exercise->getSection()?->getId();
        \assert(null !== $sectionId);
        $rows = $this->publishedInSection($sectionId)->select('e.id, e.title')->getQuery()->getArrayResult();
        foreach ($rows as $index => $row) {
            if ($row['id'] === $exercise->getId()) {
                return array_filter(['prev' => $rows[$index - 1] ?? null, 'next' => $rows[$index + 1] ?? null]);
            }
        }

        return [];
    }

    private function publishedInSection(int|string $sectionId): QueryBuilder
    {
        return $this->publishedInProgram()
            ->andWhere('s.id = :sectionId')->setParameter('sectionId', $sectionId)
            ->orderBy('e.position', 'ASC')->addOrderBy('e.id', 'ASC');
    }

    public function publishedExercise(string $id, bool $lockForGrading = false): ?TrainingExercise
    {
        $query = $this->publishedInProgram()->addSelect('s')
            ->andWhere('e.id = :id')->setParameter('id', $id)
            ->getQuery();
        if ($lockForGrading) {
            $query->setLockMode(LockMode::PESSIMISTIC_READ)->setHint(Query::HINT_REFRESH, true);
        }

        return $query->getOneOrNullResult();
    }

    /** @return list<array{id: int, name: string, practiced: int, total: int}> */
    public function resultModules(User $user): array
    {
        return $this->visibleResults($user)
            ->select('s.id, s.name, COUNT(DISTINCT e.id) AS total, COUNT(DISTINCT IDENTITY(a.exercise)) AS practiced')
            ->groupBy('s.id, s.name, s.position')
            ->orderBy('s.position', 'ASC')->addOrderBy('s.id', 'ASC')
            ->getQuery()->getArrayResult();
    }

    /**
     * @return array{name: string, exercises: array<int, array{
     *     title: string, accessible: bool, attempts: list<array{submittedAt: \DateTimeImmutable, score: int, total: int}>
     * }>}|null
     */
    public function moduleResults(User $user, string $sectionId): ?array
    {
        $rows = $this->visibleResults($user)
            ->select('s.name, e.id AS exerciseId, e.title, a.id AS attemptId, a.submittedAt, a.score, a.total')
            ->addSelect('CASE WHEN '.self::ACCESSIBLE.' THEN 1 ELSE 0 END AS accessible')
            ->andWhere('s.id = :sectionId')->setParameter('sectionId', $sectionId)
            ->orderBy('e.position', 'ASC')->addOrderBy('e.id', 'ASC')
            ->addOrderBy('a.submittedAt', 'DESC')->addOrderBy('a.id', 'DESC')
            ->getQuery()->getArrayResult();

        if ([] === $rows) {
            return null;
        }

        $exercises = [];
        foreach ($rows as $row) {
            if (null === $row['attemptId']) {
                continue;
            }
            $id = $row['exerciseId'];
            $exercises[$id] ??= [
                'title' => $row['title'], 'accessible' => (bool) $row['accessible'], 'attempts' => [],
            ];
            $exercises[$id]['attempts'][] = [
                'submittedAt' => $row['submittedAt'], 'score' => $row['score'], 'total' => $row['total'],
            ];
        }

        return ['name' => $rows[0]['name'], 'exercises' => $exercises];
    }

    private function visibleResults(User $user): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.section', 's')->innerJoin('s.program', 'p')
            ->leftJoin(TrainingExerciseAttempt::class, 'a', 'WITH', 'a.exercise = e AND a.user = :user')
            ->where('('.self::ACCESSIBLE.') OR a.id IS NOT NULL')
            ->setParameter('program', self::PROGRAM_SLUG)->setParameter('user', $user);
    }

    private function publishedInProgram(): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.section', 's')->innerJoin('s.program', 'p')
            ->where(self::ACCESSIBLE)->setParameter('program', self::PROGRAM_SLUG);
    }
}
