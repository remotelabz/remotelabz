<?php

namespace App\Entity;

use App\Repository\ReferenceFileRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ReferenceFileRepository::class)]
#[ORM\Table(name: 'reference_file')]
#[ORM\UniqueConstraint(name: 'uniq_reference_file_type_filename', columns: ['file_type', 'filename'])]
#[ORM\Index(name: 'idx_reference_file_type_filename', columns: ['file_type', 'filename'])]
class ReferenceFile
{
    public const TYPE_IMAGE = 'image';
    public const TYPE_ISO = 'iso';
    public const TYPE_LXC = 'lxc';

    public const ORIGIN_UPLOAD_FRONT = 'upload_front';
    public const ORIGIN_WORKER_EXPORT = 'worker_export';
    public const ORIGIN_LXC_BASE = 'lxc_base';

    public const STATUS_STAGED = 'staged';
    public const STATUS_DISTRIBUTING = 'distributing';
    public const STATUS_DISTRIBUTED = 'distributed';
    public const STATUS_FRONT_PURGED = 'front_purged';
    public const STATUS_DELETED = 'deleted';
    public const STATUS_MISSING = 'missing';

    public const ACTIVE_STATUSES = [
        self::STATUS_STAGED,
        self::STATUS_DISTRIBUTING,
        self::STATUS_DISTRIBUTED,
        self::STATUS_FRONT_PURGED,
        self::STATUS_MISSING,
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'file_type', type: 'string', length: 16)]
    private string $fileType;

    #[ORM\Column(type: 'string', length: 255)]
    private string $filename;

    #[ORM\Column(name: 'size_bytes', type: 'bigint', nullable: true)]
    private ?string $sizeBytes = null;

    #[ORM\Column(type: 'string', length: 64, nullable: true, columnDefinition: 'CHAR(64) DEFAULT NULL')]
    private ?string $sha256 = null;

    #[ORM\Column(type: 'string', length: 32)]
    private string $origin = self::ORIGIN_UPLOAD_FRONT;

    #[ORM\Column(name: 'source_worker_ip', type: 'string', length: 64, nullable: true)]
    private ?string $sourceWorkerIp = null;

    #[ORM\Column(type: 'string', length: 36, columnDefinition: 'CHAR(36) NOT NULL')]
    private string $revision;

    #[ORM\Column(name: 'front_purged_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeInterface $frontPurgedAt = null;

    #[ORM\Column(type: 'string', length: 24)]
    private string $status = self::STATUS_STAGED;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private \DateTimeInterface $updatedAt;

    /**
     * @var Collection<int, WorkerFile>
     */
    #[ORM\OneToMany(mappedBy: 'referenceFile', targetEntity: WorkerFile::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $workerFiles;

    public function __construct(string $fileType, string $filename, string $revision)
    {
        $now = new \DateTimeImmutable();
        $this->fileType = $fileType;
        $this->filename = $filename;
        $this->revision = $revision;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->workerFiles = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFileType(): string
    {
        return $this->fileType;
    }

    public function setFileType(string $fileType): self
    {
        $this->fileType = $fileType;

        return $this;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function setFilename(string $filename): self
    {
        $this->filename = $filename;

        return $this;
    }

    public function getSizeBytes(): ?int
    {
        return null === $this->sizeBytes ? null : (int) $this->sizeBytes;
    }

    public function setSizeBytes(?int $sizeBytes): self
    {
        $this->sizeBytes = null === $sizeBytes ? null : (string) $sizeBytes;

        return $this;
    }

    public function getSha256(): ?string
    {
        return $this->sha256;
    }

    public function setSha256(?string $sha256): self
    {
        $this->sha256 = $sha256 ? strtolower($sha256) : null;

        return $this;
    }

    public function getOrigin(): string
    {
        return $this->origin;
    }

    public function setOrigin(string $origin): self
    {
        $this->origin = $origin;

        return $this;
    }

    public function getSourceWorkerIp(): ?string
    {
        return $this->sourceWorkerIp;
    }

    public function setSourceWorkerIp(?string $sourceWorkerIp): self
    {
        $this->sourceWorkerIp = $sourceWorkerIp;

        return $this;
    }

    public function getRevision(): string
    {
        return $this->revision;
    }

    public function setRevision(string $revision): self
    {
        $this->revision = $revision;

        return $this;
    }

    public function getFrontPurgedAt(): ?\DateTimeInterface
    {
        return $this->frontPurgedAt;
    }

    public function setFrontPurgedAt(?\DateTimeInterface $frontPurgedAt): self
    {
        $this->frontPurgedAt = $frontPurgedAt;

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

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function touchUpdatedAt(): self
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /**
     * @return Collection<int, WorkerFile>
     */
    public function getWorkerFiles(): Collection
    {
        return $this->workerFiles;
    }

    public function addWorkerFile(WorkerFile $workerFile): self
    {
        if (!$this->workerFiles->contains($workerFile)) {
            $this->workerFiles->add($workerFile);
            $workerFile->setReferenceFile($this);
        }

        return $this;
    }

    public function removeWorkerFile(WorkerFile $workerFile): self
    {
        if ($this->workerFiles->contains($workerFile)) {
            $this->workerFiles->removeElement($workerFile);
            if ($workerFile->getReferenceFile() === $this) {
                $workerFile->setReferenceFile(null);
            }
        }

        return $this;
    }

    public function getWorkerFileForWorker(ConfigWorker $worker): ?WorkerFile
    {
        foreach ($this->workerFiles as $workerFile) {
            if ($workerFile->getWorker()?->getId() === $worker->getId()) {
                return $workerFile;
            }
        }

        return null;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }
}
