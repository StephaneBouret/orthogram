<?php

namespace App\Entity;

use App\Repository\TrainingExerciseRepository;
use App\Services\FillBlanksDocument;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** @phpstan-import-type Sentence from FillBlanksDocument */
#[ORM\Entity(repositoryClass: TrainingExerciseRepository::class)]
class TrainingExercise
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull(message: 'Choisissez une section.')]
    private ?Sections $section = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Courses $revisionCourse = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    private string $title = '';

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(normalizer: 'trim')]
    private string $instruction = '';

    #[ORM\Column(options: ['default' => 0])]
    #[Assert\PositiveOrZero]
    private int $position = 0;

    #[ORM\Column(options: ['default' => false])]
    private bool $published = false;

    /** @var array{schemaVersion: int, type: string, sentences: list<Sentence>} */
    #[ORM\Column(type: Types::JSON)]
    private array $content = ['schemaVersion' => FillBlanksDocument::VERSION, 'type' => FillBlanksDocument::TYPE, 'sentences' => []];

    public function __toString(): string
    {
        return $this->title;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSection(): ?Sections
    {
        return $this->section;
    }

    public function setSection(?Sections $section): void
    {
        $this->section = $section;
    }

    public function getRevisionCourse(): ?Courses
    {
        return $this->revisionCourse;
    }

    public function setRevisionCourse(?Courses $revisionCourse): void
    {
        $this->revisionCourse = $revisionCourse;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getInstruction(): string
    {
        return $this->instruction;
    }

    public function setInstruction(string $instruction): void
    {
        $this->instruction = $instruction;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function isPublished(): bool
    {
        return $this->published;
    }

    public function setPublished(bool $published): void
    {
        $this->published = $published;
    }

    public function getPublicationLabel(): string
    {
        return $this->published ? 'Publié' : 'Brouillon';
    }

    /** @return list<Sentence> */
    public function getSentences(): array
    {
        return $this->content['sentences'];
    }

    /** @param array<int, Sentence> $sentences */
    public function setSentences(array $sentences): void
    {
        $this->content['sentences'] = array_values($sentences);
    }

    #[Assert\Callback]
    public function validateSentences(ExecutionContextInterface $context): void
    {
        try {
            FillBlanksDocument::sentences($this->getSentences());
        } catch (\InvalidArgumentException $error) {
            $context->buildViolation($error->getMessage())->atPath('sentences')->addViolation();
        }
    }
}
