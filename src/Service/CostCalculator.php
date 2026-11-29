<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ChargingSession;

/**
 * Charging cost in integer cents: energy (Wh) x price (cents per kWh) / 1000, rounded half up.
 * No floats, so there are no rounding surprises, and the inputs are capped so the intermediate
 * product can never overflow an integer.
 */
final class CostCalculator
{
    public function costCents(int $energyWh, int $priceCentsPerKwh): int
    {
        if ($energyWh < 0 || $energyWh > ChargingSession::MAX_ENERGY_WH) {
            throw new \InvalidArgumentException(sprintf('Energy must be between 0 and %d Wh.', ChargingSession::MAX_ENERGY_WH));
        }
        if ($priceCentsPerKwh < 0 || $priceCentsPerKwh > ChargingSession::MAX_PRICE_CENTS_PER_KWH) {
            throw new \InvalidArgumentException(sprintf('The price must be between 0 and %d cents per kWh.', ChargingSession::MAX_PRICE_CENTS_PER_KWH));
        }

        // floor(x / 1000 + 1/2) written with integers only: (2x + 1000) / 2000.
        return intdiv(2 * $energyWh * $priceCentsPerKwh + 1000, 2000);
    }
}
