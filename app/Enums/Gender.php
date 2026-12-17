<?php

namespace App\Enums;

enum Gender: string
{
    case Male = 'male';
    case Female = 'female';
    case Other = 'other';
    case PreferNotToSay = 'prefer_not_to_say';
    /** Not recorded, e.g. billing-only number-only registration. */
    case Unknown = 'unknown';

    /** Options for people filling a form; "unknown" is set by the system only. */
    public static function selectable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $gender) => $gender !== self::Unknown));
    }

    public function label(): string
    {
        return match ($this) {
            self::Male => 'Mwanaume',
            self::Female => 'Mwanamke',
            self::Other => 'Nyingine',
            self::PreferNotToSay => 'Sipendi kusema',
            self::Unknown => 'Haijulikani',
        };
    }
}
