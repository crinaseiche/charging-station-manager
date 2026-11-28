<?php

declare(strict_types=1);

namespace App\Enum;

enum StationStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Maintenance = 'maintenance';
}
