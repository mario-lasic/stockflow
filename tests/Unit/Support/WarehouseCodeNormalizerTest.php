<?php

namespace Tests\Unit\Support;

use App\Support\WarehouseCodeNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WarehouseCodeNormalizerTest extends TestCase
{
    public static function warehouseCodes(): array
    {
        return [
            'uppercase' => ['WH-001', 'WH-001'],
            'lowercase' => ['wh-001', 'WH-001'],
            'mixed case' => ['Wh-001', 'WH-001'],
            'surrounding spaces' => [' WH-001 ', 'WH-001'],
            'surrounding whitespace' => ["\twh-001\n", 'WH-001'],
            'numeric code' => ['001', '001'],
            'internal whitespace preserved' => ['wh 001', 'WH 001'],
            'invalid characters preserved' => ['wh_001', 'WH_001'],
            'empty input' => ['', ''],
            'whitespace only' => ['   ', ''],
            'non-ASCII characters preserved' => ['wh-ß', 'WH-ß'],
        ];
    }

    #[DataProvider('warehouseCodes')]
    public function test_warehouse_code_is_normalized(
        string $code,
        string $expected,
    ): void {
        $result = WarehouseCodeNormalizer::normalize($code);

        $this->assertSame($expected, $result);
    }
}
