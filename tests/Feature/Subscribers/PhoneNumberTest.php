<?php

namespace Tests\Feature\Subscribers;

use App\Services\Subscribers\PhoneNumber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhoneNumberTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            ['0772 123 456', 'UG', '+256772123456'],
            ['772123456', 'UG', '+256772123456'],
            ['256772123456', 'UG', '+256772123456'],
            ['+256 (772) 123-456', 'KE', '+256772123456'],
            ['00254712345678', 'UG', '+254712345678'],
            ['0712 345 678', 'KE', '+254712345678'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_normalized(string $input, string $country, string $expected): void
    {
        $this->assertSame($expected, app(PhoneNumber::class)->toE164($input, $country));
    }

    public function test_invalid_numbers_are_rejected(): void
    {
        foreach ([['call me', 'UG'], ['12345', 'UG'], ['07721234', 'UG'], ['+25612345', 'UG'], ['0772123456', 'ZZ']] as [$input, $country]) {
            try {
                app(PhoneNumber::class)->toE164($input, $country);
                $this->fail("{$input} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
