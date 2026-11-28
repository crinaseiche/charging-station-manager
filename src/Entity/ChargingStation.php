<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\StationStatus;
use App\Repository\ChargingStationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ChargingStationRepository::class)]
#[ORM\Table(name: 'charging_station')]
#[ORM\UniqueConstraint(name: 'uniq_charging_station_serial_number', columns: ['serial_number'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['serialNumber'], message: 'A charging station with this serial number already exists.')]
class ChargingStation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 150)]
    private string $name;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private string $serialNumber;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $address;

    /** Maximum charging power in kilowatts. */
    #[ORM\Column(type: Types::FLOAT)]
    #[Assert\Positive]
    private float $maxPowerKw;

    #[ORM\Column(length: 20, enumType: StationStatus::class)]
    private StationStatus $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $name,
        string $serialNumber,
        string $address,
        float $maxPowerKw,
        StationStatus $status,
    ) {
        $this->name = $name;
        $this->serialNumber = $serialNumber;
        $this->address = $address;
        $this->maxPowerKw = $maxPowerKw;
        $this->status = $status;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    /** Refreshes the modification timestamp whenever Doctrine is about to UPDATE this row. */
    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /** The serial number identifies the physical station and is intentionally not changeable. */
    public function getSerialNumber(): string
    {
        return $this->serialNumber;
    }

    public function getAddress(): string
    {
        return $this->address;
    }

    public function setAddress(string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function getMaxPowerKw(): float
    {
        return $this->maxPowerKw;
    }

    public function setMaxPowerKw(float $maxPowerKw): static
    {
        $this->maxPowerKw = $maxPowerKw;

        return $this;
    }

    public function getStatus(): StationStatus
    {
        return $this->status;
    }

    public function setStatus(StationStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
