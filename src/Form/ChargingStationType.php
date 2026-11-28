<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Create and edit form for a charging station.
 *
 * Validation rules live on the entity. The serial number identifies the physical station,
 * so it can only be entered when creating a station (option "is_edit" removes the field).
 *
 * @extends AbstractType<ChargingStation>
 */
final class ChargingStationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // The entity setters do not accept null, but a blank form field submits null. The "setter"
        // callbacks turn a blank value into one that fails validation, so the user sees an error
        // message instead of a TypeError.
        $builder->add('name', TextType::class, [
            'setter' => static function (ChargingStation $station, ?string $name): void {
                $station->setName($name ?? '');
            },
        ]);

        if (!$options['is_edit']) {
            // The entity has no serial number setter: the value is passed to the constructor
            // in "empty_data" below, so the field is not mapped onto the object.
            $builder->add('serialNumber', TextType::class, [
                'mapped' => false,
                'label' => 'Serial number',
            ]);
        }

        $builder
            ->add('address', TextType::class, [
                'setter' => static function (ChargingStation $station, ?string $address): void {
                    $station->setAddress($address ?? '');
                },
            ])
            ->add('maxPowerKw', NumberType::class, [
                'label' => 'Maximum power (kW)',
                'html5' => true,
                'attr' => ['min' => 0, 'step' => 'any'],
                'setter' => static function (ChargingStation $station, ?float $maxPowerKw): void {
                    $station->setMaxPowerKw($maxPowerKw ?? 0.0);
                },
            ])
            ->add('status', EnumType::class, [
                'class' => StationStatus::class,
                'choice_label' => static fn (StationStatus $status): string => ucfirst($status->value),
                'placeholder' => 'Select a status',
                // A missing status cannot be assigned (the setter requires a value): the object keeps
                // its previous status and this constraint makes the form invalid.
                'setter' => static function (ChargingStation $station, ?StationStatus $status): void {
                    if (null !== $status) {
                        $station->setStatus($status);
                    }
                },
                'constraints' => [new NotBlank()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ChargingStation::class,
            'is_edit' => false,
            'empty_data' => static function (FormInterface $form): ChargingStation {
                $name = $form->get('name')->getData();
                $serialNumber = $form->has('serialNumber') ? $form->get('serialNumber')->getData() : null;
                $address = $form->get('address')->getData();
                $maxPowerKw = $form->get('maxPowerKw')->getData();
                $status = $form->get('status')->getData();

                // Missing or invalid values fall back to values that fail validation, so the
                // user sees an error message instead of a TypeError.
                return new ChargingStation(
                    is_string($name) ? $name : '',
                    is_string($serialNumber) ? $serialNumber : '',
                    is_string($address) ? $address : '',
                    is_numeric($maxPowerKw) ? (float) $maxPowerKw : 0.0,
                    $status instanceof StationStatus ? $status : StationStatus::Active,
                );
            },
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
