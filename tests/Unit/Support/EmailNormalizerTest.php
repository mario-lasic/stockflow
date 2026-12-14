<?php

namespace Tests\Unit\Support;

use App\Support\EmailNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmailNormalizerTest extends TestCase
{
    public static function emailAddresses(): array
    {
        return [
            'uppercase' => [
                'ADMIN@EXAMPLE.COM',
                'admin@example.com',
            ],
            'mixed case' => [
                'Admin@Example.com',
                'admin@example.com',
            ],
            'surrounding whitespace' => [
                ' admin@example.com ',
                'admin@example.com',
            ],
            'mixed case and whitespace' => [
                ' Admin@Example.com ',
                'admin@example.com',
            ],
            'already normalized' => [
                'admin@example.com',
                'admin@example.com',
            ],
            'empty input' => [
                '',
                '',
            ],
        ];
    }

    #[DataProvider('emailAddresses')]
    public function test_email_is_normalized(
        string $email,
        string $expected,
    ): void {
        $result = EmailNormalizer::normalize($email);
        $this->assertSame($expected, $result);
    }
}
