<?php

declare(strict_types=1);

namespace App\Enum\Card;

enum CardImageVariantEnum: string
{
    case THUMB = 'thumb';
    case FULL = 'full';

    public function maxWidth(): int
    {
        return match ($this) {
            self::THUMB => 240,
            self::FULL => 1024,
        };
    }

    public function quality(): int
    {
        return match ($this) {
            self::THUMB => 80,
            self::FULL => 88,
        };
    }
}
