<?php

namespace Tests\Unit\Support;

use App\Support\ProductSkuNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductSkuNormalizerTest extends TestCase
{
    public static function skus(): array
    {
        return [
            'canonical' => ['CNC-001', 'CNC-001'],
            'lowercase' => ['cnc-001', 'CNC-001'],
            'mixed case' => ['Din.912-m8', 'DIN.912-M8'],
            'surrounding spaces' => [' SKF_6205 ', 'SKF_6205'],
            'surrounding whitespace' => ["\tcnc-001\n", 'CNC-001'],
            'numeric' => ['001', '001'],
            'internal whitespace preserved' => ['cnc 001', 'CNC 001'],
            'non-ASCII preserved for validation' => ['cnc-Č', 'CNC-Č'],
            'empty' => ['', ''],
            'whitespace only' => ['   ', ''],
            'surrounding form feed' => ["\fcnc-001\f", 'CNC-001'],
            'NUL preserved for validation' => ["\0cnc-001\0", "\0CNC-001\0"],
        ];
    }

    #[DataProvider('skus')]
    public function test_sku_is_normalized(string $input, string $expected): void
    {
        $this->assertSame($expected, ProductSkuNormalizer::normalize($input));
    }
}
