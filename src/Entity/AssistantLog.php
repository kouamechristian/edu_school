<?php

namespace App\Entity;

use App\Repository\AssistantLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Journal des questions posées à l'assistant IA (suivi d'usage et de coût).
 */
#[ORM\Entity(repositoryClass: AssistantLogRepository::class)]
#[ORM\Table(name: 'assistant_log')]
#[ORM\Index(columns: ['created_at'], name: 'idx_assistant_log_created_at')]
class AssistantLog implements SchoolOwnedInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: School::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?School $school = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $question = '';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $toolsCalled = [];

    /** Durée totale de l'échange, en millisecondes. */
    #[ORM\Column]
    private int $durationMs = 0;

    /** Tokens d'entrée (cache inclus), cumulés sur tous les tours. */
    #[ORM\Column]
    private int $inputTokens = 0;

    #[ORM\Column]
    private int $outputTokens = 0;

    /** Détail brut du champ « usage » de l'API, cumulé. @var array<string, int> */
    #[ORM\Column(name: 'api_usage', type: Types::JSON)]
    private array $usage = [];

    #[ORM\Column]
    private bool $success = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getSchool(): ?School
    {
        return $this->school;
    }

    public function setSchool(School $school): static
    {
        $this->school = $school;

        return $this;
    }

    public function getQuestion(): string
    {
        return $this->question;
    }

    public function setQuestion(string $question): static
    {
        $this->question = $question;

        return $this;
    }

    /** @return list<string> */
    public function getToolsCalled(): array
    {
        return $this->toolsCalled;
    }

    /** @param list<string> $toolsCalled */
    public function setToolsCalled(array $toolsCalled): static
    {
        $this->toolsCalled = $toolsCalled;

        return $this;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function setDurationMs(int $durationMs): static
    {
        $this->durationMs = $durationMs;

        return $this;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function setInputTokens(int $inputTokens): static
    {
        $this->inputTokens = $inputTokens;

        return $this;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function setOutputTokens(int $outputTokens): static
    {
        $this->outputTokens = $outputTokens;

        return $this;
    }

    /** @return array<string, int> */
    public function getUsage(): array
    {
        return $this->usage;
    }

    /** @param array<string, int> $usage */
    public function setUsage(array $usage): static
    {
        $this->usage = $usage;

        return $this;
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    public function setSuccess(bool $success): static
    {
        $this->success = $success;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
