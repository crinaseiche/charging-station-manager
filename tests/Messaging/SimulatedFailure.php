<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

/** A dedicated exception, so a failing assertion inside a transaction is never mistaken for the simulated failure. */
final class SimulatedFailure extends \RuntimeException
{
}
