<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\StationInput;
use App\Entity\ChargingStation;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Write operations on charging stations, shared by the web interface and the REST API.
 *
 * The business rules are the constraints on the entity; this service runs them for API input and
 * turns the unique-index race into a DuplicateSerialNumberException. Reading stays in the repository.
 */
final class StationService
{
    private const FIELDS_FOR_CREATE = ['name', 'serialNumber', 'address', 'maxPowerKw', 'status'];
    private const FIELDS_FOR_REPLACE = ['name', 'address', 'maxPowerKw', 'status'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * Persists a station that is already valid (the web form validated it).
     *
     * @throws DuplicateSerialNumberException
     */
    public function add(ChargingStation $station): void
    {
        try {
            $this->entityManager->persist($station);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            throw new DuplicateSerialNumberException($e);
        }
    }

    /**
     * @throws ValidationFailedException
     * @throws DuplicateSerialNumberException
     */
    public function create(StationInput $input): ChargingStation
    {
        $this->assertSent($input, self::FIELDS_FOR_CREATE);

        $station = new ChargingStation($input->name, $input->serialNumber, $input->address, $input->maxPowerKw, $input->status);
        $this->assertValid($station);
        $this->add($station);

        return $station;
    }

    /**
     * PUT: every field except the serial number must be sent.
     *
     * @throws ValidationFailedException
     */
    public function replace(ChargingStation $station, StationInput $input): void
    {
        $this->assertSent($input, self::FIELDS_FOR_REPLACE, $station);
        $this->applyAndSave($station, $input);
    }

    /**
     * PATCH: only the fields that were sent are changed.
     *
     * @throws ValidationFailedException
     */
    public function update(ChargingStation $station, StationInput $input): void
    {
        $this->assertSent($input, [], $station);
        $this->applyAndSave($station, $input);
    }

    public function delete(ChargingStation $station): void
    {
        $this->entityManager->remove($station);
        $this->entityManager->flush();
    }

    private function applyAndSave(ChargingStation $station, StationInput $input): void
    {
        if ($input->wasSent('name')) {
            $station->setName($input->name);
        }
        if ($input->wasSent('address')) {
            $station->setAddress($input->address);
        }
        if ($input->wasSent('maxPowerKw')) {
            $station->setMaxPowerKw($input->maxPowerKw);
        }
        if ($input->wasSent('status')) {
            $station->setStatus($input->status);
        }

        $this->assertValid($station);
        $this->entityManager->flush();
    }

    /**
     * Rejects input that misses a required field or tries to change the serial number of an existing station.
     *
     * @param list<string> $required
     */
    private function assertSent(StationInput $input, array $required, ?ChargingStation $existing = null): void
    {
        $violations = new ConstraintViolationList();

        foreach ($required as $field) {
            if (!$input->wasSent($field)) {
                $violations->add(new ConstraintViolation('This field is missing.', null, [], $input, $field, null));
            }
        }

        if (null !== $existing && $input->wasSent('serialNumber') && $input->serialNumber !== $existing->getSerialNumber()) {
            $violations->add(new ConstraintViolation('The serial number of a charging station cannot be changed.', null, [], $input, 'serialNumber', $input->serialNumber));
        }

        if (\count($violations) > 0) {
            throw new ValidationFailedException($input, $violations);
        }
    }

    private function assertValid(ChargingStation $station): void
    {
        $violations = $this->validator->validate($station);

        if (\count($violations) > 0) {
            throw new ValidationFailedException($station, $violations);
        }
    }
}
