<?php

namespace App\Enums;

enum UnitStatus: string
{
    /** Estados que no cuentan como stock utilizable. */
    public static function unusable(): array
    {
        return [self::Retired, self::Maintenance, self::Sold];
    }

    case Available = 'available';
    case Rented = 'rented';
    case Maintenance = 'maintenance';
    case Retired = 'retired';
    case Sold = 'sold';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Disponible',
            self::Rented => 'Alquilada',
            self::Maintenance => 'En reparación',
            self::Retired => 'De baja',
            self::Sold => 'Vendida',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Available => 'green',
            self::Rented => 'blue',
            self::Maintenance => 'amber',
            self::Retired => 'grey',
            self::Sold => 'grey',
        };
    }
}
