<?php

declare(strict_types=1);

namespace App\Enum;

enum ReportGroupBy: string
{
    case Station = 'station';
    case Day = 'day';
}
