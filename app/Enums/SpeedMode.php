<?php

declare(strict_types=1);

namespace App\Enums;

enum SpeedMode: string
{
    case None = 'none';
    case Fit = 'fit';
    case Manual = 'manual';
}
