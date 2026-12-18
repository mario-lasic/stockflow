<?php

namespace App\Enums;

enum StockDocumentType: string
{
    case Receipt = 'receipt';

    case Issue = 'issue';

    public function numberPrefix(): string
    {
        return match ($this) {
            self::Receipt => 'REC',
            self::Issue => 'ISS',
        };
    }
}
