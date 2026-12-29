<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use JMS\Serializer\Annotation as Serializer;
use Symfony\Component\Validator\Constraints as Assert;
use App\Entity\Interface\DirectoryAwareInterface;
use App\Entity\Trait\DirectoryAwareTrait;
use App\Entity\Directory;

/**
 * Represents a disk image with metadata
 *
 *
 * @author Julien Hubert
 * @author Florent Nolot
 */
#[ORM\Entity(repositoryClass: 'App\Repository\OperatingSystemRepository')]
#[Serializer\XmlRoot('operating_system')]
class OperatingSystem implements DirectoryAwareInterface
{
    use DirectoryAwareTrait;

    /**
     * @var int
     */
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Serializer\XmlAttribute]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'api_get_device', 'api_delete_os','sandbox'])]
    private $id;

    /**
     * @var string
     */
    #[ORM\Column(type: 'string', length: 255)]
    #[Serializer\XmlAttribute]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'api_get_device', 'api_get_lab_instance', 'export_lab', 'worker', 'sandbox'])]
    private $name;

    /**
     * @var string
     */
    #[Assert\Url]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Exclude]
    private $imageUrl;

    /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_delete_os'])]
    private $imageFilename;

    /**
     * @var string
     */
    #[Serializer\XmlAttribute]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'export_lab', 'api_get_lab_instance', 'worker', 'sandbox'])]
    private $image;

    #[Assert\NotNull]
    #[Assert\Valid]
    #[ORM\ManyToOne(targetEntity: 'App\Entity\Hypervisor')]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_device', 'api_delete_os', 'export_lab', 'api_get_lab_instance', 'worker'])]
    private $hypervisor;

    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'text', nullable: true)]
    #[Serializer\Groups(['api_get_lab', 'api_get_lab_template', 'export_lab'])]
    private $description = Null;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Arch')]
    #[ORM\JoinColumn(nullable: true)]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'api_get_device', 'export_lab', 'worker','sandbox'])]
    private $arch = Null;

    /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(name: 'os_release', type: 'string', length: 100, nullable: true)]
    #[Serializer\XmlAttribute]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'api_get_device', 'export_lab','worker'])]
    private $release;

    /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 50, nullable: true)]
    #[Serializer\XmlAttribute]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'api_get_device', 'export_lab','worker'])]
    private $version;

    #[Assert\Valid]
    #[ORM\ManyToOne(targetEntity: 'App\Entity\FlavorDisk')]
    #[ORM\JoinColumn(nullable: true)]
    #[Serializer\Groups(['api_get_operating_system', 'api_get_lab_template', 'api_get_device', 'export_lab', 'worker'])]
    private $flavorDisk = null;

    #[ORM\ManyToOne(targetEntity: Directory::class, inversedBy: 'operatingSystems')]
    #[ORM\JoinColumn(name: 'directory_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Serializer\Groups(['api_directory_aware'])]
    private ?Directory $directory = null;


    public function getFlavorDisk(): ?FlavorDisk
    {
        return $this->flavorDisk;
    }

    public function setFlavorDisk(?FlavorDisk $flavorDisk): self
    {
        $this->flavorDisk = $flavorDisk;

        return $this;
    }
    
    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function setImageUrl(?string $imageUrl): self
    {
        $this->imageUrl = $imageUrl;

        return $this;
    }

    public function getImageFilename(): ?string
    {
        return $this->imageFilename;
    }

    public function setImageFilename(?string $imageFilename): self
    {
        // SECURITY FIX (H3): imageFilename is interpolated into filesystem
        // paths (lab export, worker distribution). Reduce it to a plain
        // basename and reject path separators / traversal sequences so the
        // value can never escape the intended directory.
        $this->imageFilename = self::sanitizeImageFilename($imageFilename);

        return $this;
    }

    /**
     * SECURITY FIX (H3): keep only the basename and strip traversal.
     */
    public static function sanitizeImageFilename(?string $imageFilename): ?string
    {
        if (null === $imageFilename) {
            return null;
        }
        $trimmed = trim($imageFilename);
        if ('' === $trimmed) {
            return null;
        }
        // Normalise separators and take the last path component.
        $normalized = str_replace('\\', '/', $trimmed);
        $base = basename($normalized);
        // Reject anything that still carries traversal or a leading dot.
        if ('' === $base || '.' === $base || '..' === $base
            || str_contains($base, '..') || str_starts_with($base, '.')
            || preg_match('/[^A-Za-z0-9._\-]/', $base)) {
            return null;
        }
        return $base;
    }

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(?string $image): self
    {
        $this->image = $image;

        return $this;
    }

    public function getHypervisor(): ?Hypervisor
    {
        return $this->hypervisor;
    }

    public function setHypervisor(?Hypervisor $hypervisor): self
    {
        $this->hypervisor = $hypervisor;

        return $this;
    }

    public function getArch(): ?Arch
    {
        return $this->arch;
    }

    public function setArch(?Arch $arch): self
    {
        $this->arch = $arch;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function getRelease(): ?string
    {
        return $this->release;
    }

    public function setRelease(?string $release): self
    {
        $this->release = $release;

        return $this;
    }

    public function getVersion(): ?string
    {
        return $this->version;
    }

    public function setVersion(?string $version): self
    {
        $this->version = $version;

        return $this;
    }
}