<?php

namespace App\Enums;

enum BusinessUnit: string
{
    case Imd = 'IMD';
    case Lighting = 'Lighting';
    case Olson = 'Olson';

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_column(self::cases(), 'value'));
    }
}
