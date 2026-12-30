<?php

namespace App\Entity;

use App\Utils\Uuid;
use App\Entity\OperatingSystem;
use App\Entity\Hypervisor;
use App\Entity\PduOutletDevice;
use App\Entity\ControlProtocolType;
use Doctrine\ORM\Mapping as ORM;
use App\Instance\InstanciableInterface;
use Doctrine\Common\Collections\Collection;
use JMS\Serializer\Annotation as Serializer;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Component\Validator\Constraints as Assert;
use App\Entity\Interface\DirectoryAwareInterface;
use App\Entity\Trait\DirectoryAwareTrait;
use App\Entity\Directory;

#[ORM\Entity(repositoryClass: 'App\Repository\DeviceRepository')]
class Device implements InstanciableInterface, DirectoryAwareInterface
{

    use DirectoryAwareTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Serializer\Groups(['api_get_device', 'api_get_lab', 'api_get_network_interface', 'api_get_device_instance', 'sandbox', 'api_get_lab_instance', 'api_get_lab_template'])]
    private $id;

    #[Assert\NotBlank]
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255)]
    #[Serializer\Groups(['api_get_device', 'api_get_lab_template', 'export_lab', 'worker', 'sandbox', 'api_get_device_instance', 'api_get_lab_instance'])]
    private $name;

    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'api_get_lab_template'])]
    private $brand;

    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'api_get_lab_template'])]
    private $model;

    #[Assert\Type(type: 'integer')]
    #[ORM\Column(type: 'integer')]
    #[Serializer\Groups([])]
    private int $launchOrder;

    #[Assert\File(mimeTypes: ['text/x-shellscript', 'application/x-sh'])]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $launchScript;

    #[ORM\OneToMany(targetEntity: 'App\Entity\NetworkInterface', mappedBy: 'device', cascade: ['persist', 'remove'])]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'api_get_lab_template','sandbox'])]
    private $networkInterfaces;

    #[Assert\NotNull]
    #[ORM\Column(type: 'string', length: 20, options: ['default' => 'eth'])]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'api_get_lab_template'])]
    private $networkInterfaceTemplate = "eth";

    #[ORM\ManyToMany(targetEntity: 'App\Entity\Lab', mappedBy: 'devices')]
    #[Serializer\Groups(['api_get_device'])]
    private $labs;

    #[ORM\Column(type: 'string', length: 255)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_instance', 'api_get_lab_template','sandbox'])]
    // vm, container, physical, switch, ...
    private $type = "vm";

    #[ORM\Column(type: 'integer')]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template', 'sandbox'])]
    private $nbCpu;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template', 'sandbox'])]
    private $nbCore;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template', 'sandbox'])]
    private $nbSocket;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template', 'sandbox'])]
    private $nbThread;

    #[ORM\Column(type: 'integer')]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template', 'api_get_lab_instance', 'sandbox'])]
    // To identify virtual equipement or physical
    // For example, only physical (virtuality=0) can be booked
    private int $virtuality;

     #[Assert\Ip(version: 4)]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template'])]
    private $ip;

    #[Assert\Range(min: 0, max: 65536)]
    #[ORM\Column(type: 'integer', nullable: true)]
    #[Serializer\XmlAttribute]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template'])]
    private $port;

    #[ORM\OneToOne(targetEntity: 'App\Entity\PduOutletDevice', mappedBy: 'device')]
    #[Serializer\Groups(['worker', 'api_get_device'])]
    private $outlet;

    #[ORM\ManyToOne(targetEntity: 'App\Entity\Hypervisor')]
    #[Serializer\Groups(['api_get_device', 'api_get_device_instance', 'api_get_lab_instance', 'export_lab', 'worker', 'sandbox', 'api_get_lab_template'])]
    private $hypervisor;

    #[Assert\NotNull]
    #[Assert\Valid]
    #[ORM\ManyToOne(targetEntity: 'App\Entity\OperatingSystem')]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'api_get_lab_instance', 'worker', 'api_get_lab_template','sandbox'])]
    private $operatingSystem;

    #[ORM\OneToOne(targetEntity: 'App\Entity\NetworkInterface', cascade: ['persist', 'remove'])]
    private $controlInterface;

    #[Assert\NotNull]
    #[Assert\Valid]
    #[ORM\ManyToOne(targetEntity: 'App\Entity\Flavor')]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'worker', 'api_get_lab_template','sandbox'])]
    private $flavor;

    #[ORM\Column(type: 'string', length: 255)]
    #[Serializer\Groups(['api_get_device', 'worker', 'api_get_lab_template'])]
    private $uuid;

    #[Assert\Type(type: '\DateTimeInterface')]
    #[ORM\Column(type: 'datetime_immutable')]
    #[Serializer\Groups(['api_get_device'])]
    private $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Serializer\Groups(['api_get_device'])]
    private $lastUpdated;

    #[Assert\NotNull]
    #[Assert\Valid]
    #[ORM\ManyToMany(targetEntity: 'App\Entity\ControlProtocolType', mappedBy: 'devices', cascade: ['persist'])]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'sandbox', 'api_get_lab_template'])]
    private $controlProtocolTypes;

    #[ORM\OneToOne(targetEntity: 'App\Entity\EditorData', cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'editor_data_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[Serializer\Groups(['api_get_device', 'export_lab', 'api_get_lab_template','sandbox'])]
    private $editorData;

    #[Assert\NotNull]
    #[Assert\Type(type: 'boolean')]
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    #[Serializer\Groups(['api_get_device'])]
    private $isTemplate;

    /**
     * Hidden devices are only visible to the lab author and system admins.
     * They are never exposed to the other users of the lab (nodes, topology,
     * instances) and only the lab author is notified of their state changes.
     */
    #[Assert\Type(type: 'boolean')]
    #[ORM\Column(type: 'boolean', options: ['default' => 0])]
    #[Serializer\Groups(['api_get_device', 'api_get_lab', 'api_get_lab_instance', 'api_get_lab_template', 'export_lab', 'sandbox'])]
    private $hidden = false;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Serializer\Groups(['api_get_device'])]
    private $delay = 0;


    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    #[Serializer\Groups(['api_get_device', 'api_get_lab_template', 'export_lab', 'sandbox'])]
    private $icon = "Server_Linux.png";

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device', 'api_get_lab_template', 'export_lab'])]
    private $template;


    #[ORM\Column(type: 'integer', nullable: true)]
    #[Serializer\Groups(['api_get_device'])]
    private $count;

    #[ORM\ManyToMany(targetEntity: 'App\Entity\Lab', inversedBy: 'devicesUsingTemplates')]
    #[ORM\JoinTable(name: 'device_template_usage')]
    private $labsUsingThisTemplate;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Serializer\Groups(['api_get_device'])]
    private $postfix;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Serializer\Groups(['api_get_device'])]
    private $config = 0;

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    #[Serializer\Groups(['api_get_device'])]
    private $config_data = "";

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Serializer\Groups(['api_get_device'])]
    private $status = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    #[Serializer\Groups(['api_get_device'])]
    private $ethernet = 1;

     #[ORM\ManyToOne(targetEntity: 'App\Entity\User', inversedBy: 'createdDevices')]
    #[Serializer\Groups(['api_get_device'])]
    private $author;

    /**
     * @var Collection<int, Iso>
     */
    #[ORM\ManyToMany(targetEntity: Iso::class, inversedBy: 'devices')]
    #[ORM\JoinTable(name: 'device_iso')]
    #[Serializer\Groups(['api_get_user', 'api_get_lab_instance','api_get_device', 'api_get_lab','sandbox','worker'])]
    #[Assert\Count(
        min: 0
    )]
    private Collection $isos;

     /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device','worker','sandbox'])]

    private $cdrom_bus_type;

    /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device','worker','sandbox'])]
    private $bios_filename;

    /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device','worker','sandbox'])]
    private $bios_type;

    /**
     * @var string
     */
    #[Assert\Type(type: 'string')]
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Serializer\Groups(['api_get_device','worker','sandbox'])]
    private $other_options;

    /**
     * QEMU network card model used for every NIC of this device (e1000, virtio-net-pci, ...)
     * @var string
     */
    #[Assert\Choice(choices: ['e1000', 'e1000e', 'virtio-net-pci', 'rtl8139', 'vmxnet3'])]
    #[ORM\Column(type: 'string', length: 32, options: ['default' => 'e1000'])]
    #[Serializer\Groups(['api_get_device','worker','sandbox'])]
    private $network_card_type = 'e1000';

    /**
     * Minimum number of network interfaces the device must expose at boot.
     * Missing ones are added by the worker with user (dummy) netdevs.
     * @var int
     */
    #[Assert\Range(min: 0, max: 64)]
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Serializer\Groups(['api_get_device','worker','sandbox'])]
    private $minimum_network_interfaces = 0;

    /**
     * Expose the QEMU guest agent channel (virtio-serial) to the device.
     * Only meaningful for devices running on the qemu hypervisor.
     * @var bool
     */
    #[Assert\Type(type: 'bool')]
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Serializer\Groups(['api_get_device','worker','sandbox','export_lab'])]
    private $qemu_agent = false;

    /**
     * Use the host CPU model (-cpu host) instead of the generic max model.
     * Only meaningful for devices running on the qemu hypervisor.
     * @var bool
     */
    #[Assert\Type(type: 'bool')]
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Serializer\Groups(['api_get_device','worker','sandbox','export_lab'])]
    private $cpu_host = false;

    /**
     * Enable the QEMU USB stack (usb-tablet + usb-ehci) for the device.
     * Only meaningful for devices running on the qemu hypervisor.
     * @var bool
     */
    #[Assert\Type(type: 'bool')]
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Serializer\Groups(['api_get_device','worker','sandbox','export_lab'])]
    private $usb_enabled = false;

    #[ORM\ManyToOne(targetEntity: Directory::class, inversedBy: 'devices')]
    #[ORM\JoinColumn(name: 'directory_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Serializer\Groups(['api_directory_aware'])]
    private ?Directory $directory = null;

    public function __construct()
    {
        $this->networkInterfaces = new ArrayCollection();
        $this->uuid = (string) new Uuid();
        $this->createdAt = new \DateTimeImmutable();
        $this->labs = new ArrayCollection();
        $this->controlProtocolTypes = new ArrayCollection();
        $this->editorData = new EditorData();
        $this->editorData->setDevice($this);
        /*$this->type = 'vm';
        $this->hypervisor = 'qemu';*/
        $this->launchOrder = 0;
        $this->virtuality = 1;
        $this->isTemplate=false;
        $this->labsUsingThisTemplate = new ArrayCollection();
        $this->isos = new ArrayCollection(); // Ajout de l'initialisation
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getBrand(): ?string
    {
        return $this->brand;
    }

    public function setBrand(string $brand): self
    {
        $this->brand = $brand;

        return $this;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function setModel(string $model): self
    {
        $this->model = $model;

        return $this;
    }

    public function getLaunchOrder(): ?int
    {
        return $this->launchOrder;
    }

    public function setLaunchOrder(int $launchOrder): self
    {
        $this->launchOrder = $launchOrder;

        return $this;
    }

    public function getLaunchScript()
    {
        return $this->launchScript;
    }

    public function setLaunchScript($launchScript): self
    {
        $this->launchScript = $launchScript;

        return $this;
    }

    /**
     * @return Collection|NetworkInterface[]
     */
    public function getNetworkInterfaces()
    {
        return $this->networkInterfaces;
    }

    public function addNetworkInterface(NetworkInterface $networkInterface): self
    {
        if (!$this->networkInterfaces->contains($networkInterface)) {
            $this->networkInterfaces[] = $networkInterface;
            $networkInterface->setDevice($this);
        }

        return $this;
    }

    public function removeNetworkInterface(NetworkInterface $networkInterface): self
    {
        if ($this->networkInterfaces->contains($networkInterface)) {
            $this->networkInterfaces->removeElement($networkInterface);
            // set the owning side to null (unless already changed)
            if ($networkInterface->getDevice() === $this) {
                $networkInterface->setDevice(null);
            }
        }

        return $this;
    }

    public function getNetworkInterfaceTemplate(): ?string
    {
        return $this->networkInterfaceTemplate;
    }

    public function setNetworkInterfaceTemplate(string $networkInterfaceTemplate): self
    {
        $this->networkInterfaceTemplate = $networkInterfaceTemplate;

        return $this;
    }

    /**
     * @return Collection|Lab[]
     */
    public function getLabs()
    {
        return $this->labs;
    }

    public function addLab(Lab $lab): self
    {
        if (!$this->labs->contains($lab)) {
            $this->labs[] = $lab;
            $lab->addDevice($this);
        }

        return $this;
    }

    public function removeLab(Lab $lab): self
    {
        if ($this->labs->contains($lab)) {
            $this->labs->removeElement($lab);
            $lab->removeDevice($this);
        }

        return $this;
    }
    
    /**
     * @return Collection|Lab[]
     */
    public function getLabsUsingThisTemplate(): Collection
    {
        return $this->labsUsingThisTemplate;
    }

    public function addLabUsingTemplate(Lab $lab): self
    {
        if (!$this->labsUsingThisTemplate->contains($lab)) {
            $this->labsUsingThisTemplate[] = $lab;
        }
        return $this;
    }
    
    public function removeLabUsingTemplate(Lab $lab): self
    {
        $this->labsUsingThisTemplate->removeElement($lab);
        return $this;
    }
    
    /**
     * @return Collection|controlProtocolType[]
     */
    public function getControlProtocolTypes()
    {
        return $this->controlProtocolTypes;
    }

    public function addControlProtocolType(ControlProtocolType $controlProtocolType): self
    {
        if (!$this->controlProtocolTypes->contains($controlProtocolType)) {
            $this->controlProtocolTypes[] = $controlProtocolType;
            $controlProtocolType->addDevice($this);
        }
        return $this;
    }

    public function removeControlProtocolType(ControlProtocolType $controlProtocolType): self
    {
        if ($this->controlProtocolTypes->contains($controlProtocolType)) {
            $this->controlProtocolTypes->removeElement($controlProtocolType);
            $controlProtocolType->removeDevice($this);
        }
        return $this;
    }


    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    /**
     * A native device is handled by RemoteLabz itself (for example the
     * built-in Internet switch) instead of being a real VM/container.
     *
     * Imported EVE-NG switches (viosl2, ...) also use the "switch" type but
     * run on qemu: they must remain controllable like any other VM.
     */
    public function isNative(): bool
    {
        return 'natif' === mb_strtolower((string) $this->getHypervisor()?->getName())
            || 'natif' === mb_strtolower((string) $this->getOperatingSystem()?->getName());
    }

    public function getVirtuality(): ?int
    {
        return $this->virtuality;
    }

    public function setVirtuality(int $virtuality): self
    {
        $this->virtuality = $virtuality;

        return $this;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function setIp(?string $ip): self
    {
        $this->ip = $ip;

        return $this;
    }

    public function getPort(): ?int
    {
        return $this->port;
    }

    public function setPort(?int $port): self
    {
        $this->port = $port;

        return $this;
    }

    public function getOutlet(): ?PduOutletDevice
    {
        return $this->outlet;
    }

    public function setOutlet(?PduOutletDevice $outlet): self
    {
        if ($outlet == null) {
            if ($this->outlet != null) {
                $this->outlet->setDevice(null);
            }
        }
        else {
            $outlet->setDevice($this);
        }
        $this->outlet = $outlet;

        return $this;
    }

    public function getNbCpu(): ?int
    {
        return $this->nbCpu;
    }

    public function setNbCpu(?int $nb): self
    {
        $this->nbCpu = $nb;

        return $this;
    }

    public function getNbSocket(): ?int
    {
        return $this->nbSocket;
    }

    public function setNbSocket(?int $nb): self
    {
        $this->nbSocket = $nb;

        return $this;
    }

    public function getNbCore(): ?int
    {
        return $this->nbCore;
    }

    public function setNbCore(?int $nb): self
    {
        $this->nbCore = $nb;

        return $this;
    }

    public function getNbThread(): ?int
    {
        return $this->nbThread;
    }

    public function setNbThread(?int $nb): self
    {
        $this->nbThread = $nb;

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

    public function getOperatingSystem(): ?OperatingSystem
    {
        return $this->operatingSystem;
    }

    public function setOperatingSystem(?OperatingSystem $operatingSystem): self
    {
        $this->operatingSystem = $operatingSystem;

        return $this;
    }

    public function getControlInterface(): ?NetworkInterface
    {
        return $this->controlInterface;
    }

    public function setControlInterface(?NetworkInterface $controlInterface): self
    {
        $this->controlInterface = $controlInterface;

        return $this;
    }

    public function getFlavor(): ?Flavor
    {
        return $this->flavor;
    }

    public function setFlavor(?Flavor $flavor): self
    {
        $this->flavor = $flavor;

        return $this;
    }

    public function getUuid(): ?string
    {
        return $this->uuid;
    }

    public function setUuid(?string $uuid): self
    {
        $this->uuid = $uuid;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getLastUpdated(): ?\DateTimeInterface
    {
        return $this->lastUpdated;
    }

    public function setLastUpdated(?\DateTimeInterface $lastUpdated): self
    {
        $this->lastUpdated = $lastUpdated;

        return $this;
    }

    public function getEditorData(): ?EditorData
    {
        return $this->editorData;
    }

    public function setEditorData(?EditorData $editorData): self
    {
        $this->editorData = $editorData;

        return $this;
    }

    public function getIsTemplate(): ?bool
    {
        return $this->isTemplate;
    }

    public function setIsTemplate(bool $isTemplate): self
    {
        $this->isTemplate = $isTemplate;

        return $this;
    }

    public function getHidden(): bool
    {
        return (bool) $this->hidden;
    }

    public function setHidden(bool $hidden): self
    {
        $this->hidden = $hidden;

        return $this;
    }

    public function getDelay(): ?int
    {
        return $this->delay;
    }

    public function setDelay(int $delay): self
    {
        $this->delay = $delay;

        return $this;
    }

    public function getAuthor(): ?User
    {
        return $this->author;
    }

    public function setAuthor(?User $author): self
    {
        $this->author = $author;

        return $this;
    }

    public function getTemplate(): ?string
    {
        return $this->template;
    }

    public function setTemplate(string $template): self
    {
        $this->template = $template;

        return $this;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function setIcon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function getCount(): ?int
    {
        return $this->count;
    }

    public function setCount(int $count): self
    {
        $this->count = $count;

        return $this;
    }

    public function getPostfix(): ?int
    {
        return $this->postfix;
    }

    public function setPostfix(int $postfix): self
    {
        $this->postfix = $postfix;

        return $this;
    }

    public function getConfig(): ?int
    {
        return $this->config;
    }

    public function setConfig(int $config): self
    {
        $this->config = $config;

        return $this;
    }

    public function getConfigData(): ?string
    {
        return $this->config_data;
    }

    public function setConfigData(string $config_data): self
    {
        $this->config_data = $config_data;

        return $this;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    public function setStatus(int $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getEthernet(): ?int
    {
        return $this->ethernet;
    }

    public function setEthernet(int $ethernet): self
    {
        $this->ethernet = $ethernet;

        return $this;
    }

    /**
     * @return Collection<int, Iso>
     */
    public function getIsos(): Collection
    {
        return $this->isos;
    }

    public function addIso(Iso $iso): self
    {
        if (!$this->isos->contains($iso)) {
            $this->isos->add($iso);
        }

        return $this;
    }

    public function removeIso(Iso $iso): self
    {
        $this->isos->removeElement($iso);

        return $this;
    }

    /**
     * Récupère l'architecture du premier ISO associé
     * (tous les ISOs doivent avoir la même architecture)
     */
    public function getIsoArch(): ?Arch
    {
        if ($this->isos->isEmpty()) {
            return null;
        }

        return $this->isos->first()->getArch();
    }

    public function getCdromBusType(): ?string
    {
        return $this->cdrom_bus_type;
    }

    public function setCdromBusType(?string $cdrom_bus_type): self
    {
        $this->cdrom_bus_type = $cdrom_bus_type;

        return $this;
    }

    public function getBiosFilename(): ?string
    {
        return $this->bios_filename;
    }

    public function setBiosFilename(?string $bios_filename): self
    {
        $this->bios_filename = $bios_filename;

        return $this;
    }

    public function getBiosType(): ?string
    {
        return $this->bios_type;
    }

    public function setBiosType(?string $bios_type): self
    {
        $this->bios_type = $bios_type;

        return $this;
    }

    public function getOtherOptions(): ?string
    {
        return $this->other_options;
    }

    public function setOtherOptions(?string $other_options): self
    {
        $this->other_options = $other_options;

        return $this;
    }

    public function getNetworkCardType(): ?string
    {
        return $this->network_card_type;
    }

    public function setNetworkCardType(?string $networkCardType): self
    {
        $this->network_card_type = $networkCardType ?? 'e1000';

        return $this;
    }

    public function getMinimumNetworkInterfaces(): int
    {
        return $this->minimum_network_interfaces;
    }

    public function setMinimumNetworkInterfaces(?int $minimumNetworkInterfaces): self
    {
        $this->minimum_network_interfaces = $minimumNetworkInterfaces ?? 0;

        return $this;
    }

    public function isQemuAgent(): bool
    {
        return (bool) $this->qemu_agent;
    }

    public function setQemuAgent(?bool $qemuAgent): self
    {
        $this->qemu_agent = $qemuAgent ?? false;

        return $this;
    }

    public function isCpuHost(): bool
    {
        return (bool) $this->cpu_host;
    }

    public function setCpuHost(?bool $cpuHost): self
    {
        $this->cpu_host = $cpuHost ?? false;

        return $this;
    }

    public function isUsbEnabled(): bool
    {
        return (bool) $this->usb_enabled;
    }

    public function setUsbEnabled(?bool $usbEnabled): self
    {
        $this->usb_enabled = $usbEnabled ?? false;

        return $this;
    }

    public function __toString()
    {
        return $this->name;
    }

    
}
