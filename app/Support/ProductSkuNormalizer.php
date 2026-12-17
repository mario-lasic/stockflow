<?php

namespace App\Support;

class ProductSkuNormalizer
{
    public static function normalize(string $sku): string
    {
        return strtoupper(trim($sku, " \t\n\r\f\v"));
    }
}
