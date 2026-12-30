<?php

namespace App\Entity;

use App\Repository\WorkerFileRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WorkerFileRepository::class)]
#[ORM\Table(name: 'worker_file')]
#[ORM\UniqueConstraint(name: 'uniq_worker_file_reference_worker', columns: ['reference_file_id', 'worker_id'])]
#[ORM\Index(name: 'idx_worker_file_worker_status', columns: ['worker_id', 'status'])]
class WorkerFile
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COPYING = 'copying';
    public const STATUS_COPIED = 'copied';
    public const STATUS_MISSING = 'missing';
    public const STATUS_ERROR = 'error';
    public const STATUS_DELETED = 'deleted';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ReferenceFile::class, inversedBy: 'workerFiles')]
    #[ORM\JoinColumn(name: 'reference_file_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?ReferenceFile $referenceFile = null;

    #[ORM\ManyToOne(targetEntity: ConfigWorker::class)]
    #[ORM\JoinColumn(name: 'worker_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?ConfigWorker $worker = null;

    #[ORM\Column(type: 'string', length: 16)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $source = null;

    #[ORM\Column(name: 'observed_size', type: 'bigint', nullable: true)]
    private ?string $observedSize = null;

    #[ORM\Column(name: 'observed_sha256', type: 'string', length: 64, nullable: true, columnDefinition: 'CHAR(64) DEFAULT NULL')]
    private ?string $observedSha256 = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column(name: 'last_error', type: 'text', nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'copied_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeInterface $copiedAt = null;

    #[ORM\Column(name: 'last_verified_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeInterface $lastVerifiedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReferenceFile(): ?ReferenceFile
    {
        return $this->referenceFile;
    }

    public function setReferenceFile(?ReferenceFile $referenceFile): self
    {
        $this->referenceFile = $referenceFile;

        return $this;
    }

    public function getWorker(): ?ConfigWorker
    {
        return $this->worker;
    }

    public function setWorker(?ConfigWorker $worker): self
    {
        $this->worker = $worker;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getObservedSize(): ?int
    {
        return null === $this->observedSize ? null : (int) $this->observedSize;
    }

    public function setObservedSize(?int $observedSize): self
    {
        $this->observedSize = null === $observedSize ? null : (string) $observedSize;

        return $this;
    }

    public function getObservedSha256(): ?string
    {
        return $this->observedSha256;
    }

    public function setObservedSha256(?string $observedSha256): self
    {
        $this->observedSha256 = $observedSha256 ? strtolower($observedSha256) : null;

        return $this;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): self
    {
        $this->attempts = $attempts;

        return $this;
    }

    public function incrementAttempts(): self
    {
        ++$this->attempts;

        return $this;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function setLastError(?string $lastError): self
    {
        $this->lastError = $lastError;

        return $this;
    }

    public function getCopiedAt(): ?\DateTimeInterface
    {
        return $this->copiedAt;
    }

    public function setCopiedAt(?\DateTimeInterface $copiedAt): self
    {
        $this->copiedAt = $copiedAt;

        return $this;
    }

    public function getLastVerifiedAt(): ?\DateTimeInterface
    {
        return $this->lastVerifiedAt;
    }

    public function setLastVerifiedAt(?\DateTimeInterface $lastVerifiedAt): self
    {
        $this->lastVerifiedAt = $lastVerifiedAt;

        return $this;
    }
}
