<?php

namespace App\Support;

class WarehouseCodeNormalizer
{
    public static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }
}
