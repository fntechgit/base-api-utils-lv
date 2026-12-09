<?php namespace Tests\Utils;

use libs\utils\JsonUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JsonUtilsTest extends TestCase
{
    public static function urls(): array
    {
        return [
            'null'                          => [null, null],
            'empty'                         => ['', null],
            'relative url "0"'              => ['0', '0'],
            'space in the path'             => ['https://cdn.example.com/pics/mi foto.jpg', 'https://cdn.example.com/pics/mi%20foto.jpg'],
            'accented letter'               => ['https://cdn.example.com/pics/José.png', 'https://cdn.example.com/pics/Jos%C3%A9.png'],
            'already encoded escape'        => ['https://cdn.example.com/pics/mi%20logo.png', 'https://cdn.example.com/pics/mi%20logo.png'],
            'percent that is not an escape' => ['https://cdn.example.com/pics/50%off.png', 'https://cdn.example.com/pics/50%25off.png'],
            'fragment'                      => ['https://docs.google.com/document/d/X/edit#heading=h.abc', 'https://docs.google.com/document/d/X/edit#heading=h.abc'],
            'encoded query value'           => ['https://zoom.us/j/123?pwd=a%2Bb', 'https://zoom.us/j/123?pwd=a%2Bb'],
            'plus sign'                     => ['https://cdn.example.com/pics/1+foto.jpg', 'https://cdn.example.com/pics/1+foto.jpg'],
            'query string'                  => ['https://www.youtube.com/watch?v=abc&t=10s', 'https://www.youtube.com/watch?v=abc&t=10s'],
            'reserved characters'           => ["https://example.com/a;b,c!d*e'f(g)@h~i[j]\$k", "https://example.com/a;b,c!d*e'f(g)@h~i[j]\$k"],
            'quotes and angle brackets'     => ['https://example.com/a"b<c>d', 'https://example.com/a%22b%3Cc%3Ed'],
        ];
    }

    #[DataProvider('urls')]
    public function testEncodeUrl(?string $url, ?string $expected): void
    {
        $this->assertSame($expected, JsonUtils::encodeUrl($url));
    }

    public function testEncodeUrlIsIdempotent(): void
    {
        $once = JsonUtils::encodeUrl('https://cdn.example.com/pics/mi foto José 50%off.png');

        $this->assertSame($once, JsonUtils::encodeUrl($once));
    }

    public function testToJsonInt(): void
    {
        $this->assertNull(JsonUtils::toJsonInt(null));
        $this->assertSame(0, JsonUtils::toJsonInt(''));
        $this->assertSame(0, JsonUtils::toJsonInt(0));
        $this->assertSame(12, JsonUtils::toJsonInt('12'));
    }

    public function testToJsonFloatHasNoThousandsSeparator(): void
    {
        $this->assertSame(0.0, JsonUtils::toJsonFloat(null));
        $this->assertSame(2.5, JsonUtils::toJsonFloat('2.5'));
        $this->assertSame(1234.57, JsonUtils::toJsonFloat(1234.567));
    }

    public function testToJsonMoneyRoundsToThePrecision(): void
    {
        $this->assertSame(0.0, JsonUtils::toJsonMoney(null));
        $this->assertSame(20.0, JsonUtils::toJsonMoney(19.999));
        $this->assertSame(10.5, JsonUtils::toJsonMoney(10.46, 1));
    }

    public function testToObfuscatedEmailHidesHalfOfTheLocalPart(): void
    {
        $this->assertSame('jo**@x.com', JsonUtils::toObfuscatedEmail('john@x.com'));
        $this->assertSame('first*****@example.org', JsonUtils::toObfuscatedEmail('first.last@example.org'));
    }

    public function testToNullEmail(): void
    {
        $this->assertSame('blank@blank.com', JsonUtils::toNullEmail('john@x.com'));
    }

    public function testToJsonColor(): void
    {
        $this->assertSame('#f0f0ee', JsonUtils::toJsonColor(''));
        $this->assertSame('#ff0000', JsonUtils::toJsonColor('ff0000'));
        $this->assertSame('#00ff00', JsonUtils::toJsonColor('#00ff00'));
    }

    public function testToJsonBoolean(): void
    {
        $this->assertFalse(JsonUtils::toJsonBoolean(''));
        $this->assertFalse(JsonUtils::toJsonBoolean(0));
        $this->assertTrue(JsonUtils::toJsonBoolean('1'));
    }

    public function testToEpoch(): void
    {
        $this->assertSame(0, JsonUtils::toEpoch(''));
        $this->assertSame(1704844800, JsonUtils::toEpoch('2024-01-10 00:00:00 UTC'));
    }
}
