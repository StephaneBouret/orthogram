<?php

namespace App\Repository;

use App\Entity\TrainingExercise;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<TrainingExercise> */
final class TrainingExerciseRepository extends ServiceEntityRepository
{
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

    private function publishedInProgram(): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.section', 's')->innerJoin('s.program', 'p')
            ->where('p.slug = :program')->setParameter('program', 'formation-en-orthographe')
            ->andWhere('e.published = true');
    }
}
