<?php namespace Tests\Utils;

use libs\utils\TextUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TextUtilsTest extends TestCase
{
    public static function unicodeCases(): array
    {
        return [
            'empty'           => ['', false],
            'ascii'           => ['plain ascii', false],
            'accented'        => ['José', true],
            'no-break space'  => ["a\u{00A0}b", true],
            'invalid utf-8'   => ["\xC3\x28", false],
        ];
    }

    #[DataProvider('unicodeCases')]
    public function testIsUnicode(string $str, bool $expected): void
    {
        $this->assertSame($expected, TextUtils::isUnicode($str));
    }

    public static function trimCases(): array
    {
        return [
            'empty'                       => ['', ''],
            'ascii spaces'                => ['  user@example.com  ', 'user@example.com'],
            'no-break space around'       => ["\u{00A0}user@example.com\u{00A0}", 'user@example.com'],
            'ideographic space and tab'   => ["\u{3000}\tJosé\u{2003}", 'José'],
            'zero width space'            => ["\u{200B}José", 'José'],
            'inner separators are kept'   => ["José\u{00A0}Pérez", "José\u{00A0}Pérez"],
            'invalid utf-8 uses ascii trim' => [" \xC3\x28 ", "\xC3\x28"],
        ];
    }

    #[DataProvider('trimCases')]
    public function testTrim(string $str, string $expected): void
    {
        $this->assertSame($expected, TextUtils::trim($str));
    }

    public function testPhpTrimMissesTheNoBreakSpaceThatTextUtilsRemoves(): void
    {
        $str = "user@example.com\u{00A0}";

        $this->assertSame($str, trim($str));
        $this->assertSame('user@example.com', TextUtils::trim($str));
    }
}
