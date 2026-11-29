<?php

namespace App\Entity;

use App\Doctrine\Type\UtcDateTimeImmutableType;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class TrainingExerciseAttempt
{
    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $submittedAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private TrainingExercise $exercise,
        #[ORM\Column]
        private int $score,
        #[ORM\Column]
        private int $total,
    ) {
        $this->submittedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getExercise(): TrainingExercise
    {
        return $this->exercise;
    }

    public function getSubmittedAt(): \DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function getScore(): int
    {
        return $this->score;
    }

    public function getTotal(): int
    {
        return $this->total;
    }
}
