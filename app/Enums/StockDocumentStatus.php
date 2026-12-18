<?php

namespace App\Enums;

enum StockDocumentStatus: string
{
    case Draft = 'draft';

    case Posted = 'posted';

    case Reversed = 'reversed';
}
