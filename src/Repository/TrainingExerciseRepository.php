<?php

namespace App\Repository;

use App\Entity\TrainingExercise;
use App\Entity\TrainingExerciseAttempt;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<TrainingExercise> */
final class TrainingExerciseRepository extends ServiceEntityRepository
{
    private const PROGRAM_SLUG = 'formation-en-orthographe';
    private const ACCESSIBLE = 'p.slug = :program AND e.published = true';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrainingExercise::class);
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

    /** @return list<array{id: int, sectionName: string, title: string}> */
    public function publishedTitles(string $sectionId): array
    {
        return $this->publishedInProgram()
            ->select('e.id, s.name AS sectionName, e.title')
            ->andWhere('s.id = :sectionId')->setParameter('sectionId', $sectionId)
            ->orderBy('e.position', 'ASC')->addOrderBy('e.id', 'ASC')
            ->getQuery()->getArrayResult();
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
