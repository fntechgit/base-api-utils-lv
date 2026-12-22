<?php namespace Tests\Filters;

use Tests\TestCase;
use utils\FilterParser;
use utils\FilterParserException;

/**
 * FilterParser decodes each value a second time on purpose (a literal + travels as %2B, which the
 * HTTP client encodes again as %252B). The expressions below are written the way PHP hands them
 * over after its own decode of the query string: title=@%25DA on the wire arrives as title=@%DA,
 * and filter=%DA==x arrives as the raw byte 0xDA followed by ==x. Input that is not valid UTF-8,
 * or that has characters outside the BMP, must be rejected before any query runs.
 */
final class FilterParserEncodingTest extends TestCase
{
    private const RULES = [
        'title'      => ['=@', '=='],
        'first_name' => ['=@', '=='],
    ];

    private static function parseValue(string $expression): string
    {
        $filter = FilterParser::parse($expression, self::RULES);
        $elements = $filter->getFilter('title');
        return $elements[0]->getValue();
    }

    public function testEncodedPlusIsKept(): void
    {
        $this->assertSame('C++', self::parseValue('title==C%2B%2B'));
    }

    public function testNonAsciiBmpTextIsKept(): void
    {
        $this->assertSame('José', self::parseValue('title==Jos%C3%A9'));
        $this->assertSame('€', self::parseValue('title==%E2%82%AC'));
        $this->assertSame('日本', self::parseValue('title==%E6%97%A5%E6%9C%AC'));
    }

    public function testInvalidUtf8ValueIsRejected(): void
    {
        $this->expectException(FilterParserException::class);
        FilterParser::parse('title=@%DA', self::RULES);
    }

    public function testInvalidUtf8ValueIsRejectedWithEqualOperator(): void
    {
        $this->expectException(FilterParserException::class);
        FilterParser::parse('title==%CA', self::RULES);
    }

    public function testEmojiValueIsRejected(): void
    {
        $this->expectException(FilterParserException::class);
        FilterParser::parse('title=@' . "\u{1F600}", self::RULES);
    }

    public function testEncodedEmojiValueIsRejected(): void
    {
        $this->expectException(FilterParserException::class);
        FilterParser::parse('title=@%F0%9F%98%80', self::RULES);
    }

    public function testInvalidUtf8FieldIsRejectedWithSafeMessage(): void
    {
        try {
            FilterParser::parse("\xDA==x", self::RULES);
            $this->fail('FilterParserException expected');
        } catch (FilterParserException $ex) {
            $this->assertNotFalse(json_encode(['message' => $ex->getMessage()]));
        }
    }

    public function testInvalidUtf8ExpressionWithoutOperatorIsRejectedWithSafeMessage(): void
    {
        try {
            FilterParser::parse("\xDA", self::RULES);
            $this->fail('FilterParserException expected');
        } catch (FilterParserException $ex) {
            $this->assertNotFalse(json_encode(['message' => $ex->getMessage()]));
        }
    }

    public function testInvalidUtf8OutsideMainOperatorWrapperIsRejected(): void
    {
        // a byte after the and(...) wrapper has to be rejected too
        $this->expectException(FilterParserException::class);
        FilterParser::parse("and(title==ok)\xDA", self::RULES);
    }

    public function testInvalidUtf8BeforeMainOperatorWrapperIsRejected(): void
    {
        // an unanchored wrapper regex drops everything before or( and runs first_name=@Seba
        $this->expectException(FilterParserException::class);
        FilterParser::parse('first_name=@%DAor(first_name=@Seba)', self::RULES);
    }

    public function testEmojiBeforeMainOperatorWrapperIsRejected(): void
    {
        $this->expectException(FilterParserException::class);
        FilterParser::parse("\u{1F600}or(first_name=@Seba)", self::RULES);
    }

    public function testTrailingNewlineAfterMainOperatorWrapperIsRejected(): void
    {
        // $ also matches before a final newline; the wrapper has to end the whole filter
        $this->expectException(FilterParserException::class);
        FilterParser::parse("or(title==ok)\n", self::RULES);
    }
}
