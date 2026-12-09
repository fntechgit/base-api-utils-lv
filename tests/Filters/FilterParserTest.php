<?php namespace Tests\Filters;

use models\exceptions\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use utils\Filter;
use utils\FilterElement;
use utils\FilterParser;
use utils\FiltersParams;

final class FilterParserTest extends TestCase
{
    public function testParsesOperatorsAndOrGroups(): void
    {
        $filter = FilterParser::parse(
            ['name=@foo', 'country==US,country==UK', 'id>1'],
            ['name' => ['=@'], 'country' => ['=='], 'id' => ['>']]
        );

        $name = $filter->getUniqueFilter('name');
        $this->assertSame('like', $name->getOperator());
        $this->assertSame('%foo%', $name->getValue());

        $countries = array_map(
            static fn(FilterElement $element) => $element->getValue(),
            $filter->getFilter('country')
        );
        $this->assertSame(['US', 'UK'], $countries);

        $id = $filter->getUniqueFilter('id');
        $this->assertSame('>', $id->getOperator());
        $this->assertSame('1', $id->getValue());
    }

    public function testSameFieldValuesKeepTheirOperator(): void
    {
        $filter = FilterParser::parse(
            ['id==1||2||3', 'tag==a&&b'],
            ['id' => ['=='], 'tag' => ['==']]
        );

        $id = $filter->getUniqueFilter('id');
        $this->assertSame(['1', '2', '3'], $id->getValue());
        $this->assertSame('OR', $id->getSameFieldOp());

        $tag = $filter->getUniqueFilter('tag');
        $this->assertSame(['a', 'b'], $tag->getValue());
        $this->assertSame('AND', $tag->getSameFieldOp());
    }

    public function testEscapedCommaIsPartOfTheValue(): void
    {
        $filter = FilterParser::parse(['company==Tipit\, LLC'], ['company' => ['==']]);

        $this->assertSame('Tipit, LLC', $filter->getUniqueFilter('company')->getValue());
    }

    public function testLiteralPlusSignIsKept(): void
    {
        $filter = FilterParser::parse(['email==john+doe@x.com'], ['email' => ['==']]);

        $this->assertSame('john+doe@x.com', $filter->getUniqueFilter('email')->getValue());
    }

    public function testPercentEncodedValuesAreDecoded(): void
    {
        $filter = FilterParser::parse(['name==john%20doe'], ['name' => ['==']]);

        $this->assertSame('john doe', $filter->getUniqueFilter('name')->getValue());
    }

    public static function invalidFilters(): array
    {
        return [
            'field not allowed' => ['secret==1'],
            'operator not allowed' => ['name=@foo'],
            'no operator' => ['nonsense'],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function testInvalidFiltersRaiseAValidationException(string $expression): void
    {
        $this->expectException(ValidationException::class);

        FilterParser::parse([$expression], ['name' => ['==']]);
    }

    public function testToRawSqlCombinesMainOperators(): void
    {
        $filter = FilterParser::parse(
            [
                'or(has_badge==false)',
                'and(has_ticket==false)',
                'or(ticket_type_id==12||34,badge_type_id==56||78)',
            ],
            [
                'has_badge' => ['=='],
                'has_ticket' => ['=='],
                'ticket_type_id' => ['=='],
                'badge_type_id' => ['=='],
            ]
        );

        $sql = $filter->toRawSQL([
            'has_badge' => 'HasBadge',
            'has_ticket' => 'HasTicket',
            'ticket_type_id' => 'TicketTypeID',
            'badge_type_id' => 'BadgeTypeID',
        ]);

        $this->assertSame(
            '(HasBadge = :param_1 ) AND (HasTicket = :param_2 ) OR '
            . '(( TicketTypeID = :param_3 OR TicketTypeID = :param_4 ) OR ( BadgeTypeID = :param_5 OR BadgeTypeID = :param_6 ))',
            self::normalize($sql)
        );
        $this->assertSame(
            [
                'param_1' => 'false',
                'param_2' => 'false',
                'param_3' => '12',
                'param_4' => '34',
                'param_5' => '56',
                'param_6' => '78',
            ],
            $filter->getSQLBindings()
        );
    }

    public function testBetweenOperatorBuildsARange(): void
    {
        $filter = FilterParser::parse(['duration[]600&&1800'], ['duration' => ['[]']]);

        $sql = $filter->toRawSQL(['duration' => 'Duration']);

        $this->assertSame('(( Duration >= :param_1 AND Duration <= :param_2 ))', self::normalize($sql));
        $this->assertSame(['param_1' => '600', 'param_2' => '1800'], $filter->getSQLBindings());
    }

    public function testEmailFieldsAreConvertedToPunycode(): void
    {
        $filter = FilterParser::parse(['email==user@münchen.de'], ['email' => ['==']]);

        $filter->toRawSQL(['email' => Filter::buildEmailField('Email')]);

        $this->assertSame(['param_1' => 'user@xn--mnchen-3ya.de'], $filter->getSQLBindings());
    }

    public function testEpochFieldsAreConvertedToUtcDateTimes(): void
    {
        $filter = FilterParser::parse(['created>=1704067200'], ['created' => ['>=']]);

        $filter->toRawSQL(['created' => Filter::buildDateTimeEpochField('Created')]);

        $this->assertSame(['param_1' => '2024-01-01 00:00:00'], $filter->getSQLBindings());
    }

    public function testEpochFieldsHonourTheMappingTimezone(): void
    {
        $filter = FilterParser::parse(['created>=1704067200'], ['created' => ['>=']]);

        $filter->toRawSQL(['created' => 'Created:datetime_epoch|America/Chicago']);

        $this->assertSame(['param_1' => '2023-12-31 18:00:00'], $filter->getSQLBindings());
    }

    public function testNonNumericEpochValuesAreLeftUntouched(): void
    {
        $this->assertSame('abc', Filter::convertToDateTime('abc'));
        $this->assertSame(
            ['2024-01-01 00:00:00', 'abc'],
            Filter::convertToDateTime(['1704067200', 'abc'])
        );
    }

    public function testBooleanFieldsAreConvertedToBits(): void
    {
        $filter = FilterParser::parse(['published==true', 'archived==false'], ['published' => ['=='], 'archived' => ['==']]);

        $filter->toRawSQL([
            'published' => Filter::buildBooleanField('Published'),
            'archived' => Filter::buildBooleanField('Archived'),
        ]);

        $this->assertEquals(['param_1' => 1, 'param_2' => 0], $filter->getSQLBindings());
    }

    public function testValidateRaisesAValidationExceptionWithTheFieldMessages(): void
    {
        $filter = FilterParser::parse(['id==abc'], ['id' => ['==']]);

        try {
            $filter->validate(['id' => 'integer']);
            $this->fail('validate() accepted a non integer id');
        } catch (ValidationException $ex) {
            $this->assertArrayHasKey('id', $ex->getMessages());
        }
    }

    public function testValidateAcceptsValidValues(): void
    {
        $this->expectNotToPerformAssertions();

        FilterParser::parse(['id==12||13'], ['id' => ['==']])->validate(['id' => 'integer']);
    }

    public function testValidationExceptionKeepsEveryMessage(): void
    {
        $this->assertSame(['a', 'b'], (new ValidationException(['a', 'b']))->getMessages());

        $single = new ValidationException('boom');
        $this->assertSame('boom', $single->getMessage());
        $this->assertSame(['boom'], $single->getMessages());
    }

    public function testFiltersParamsReadsTheFilterQueryParam(): void
    {
        $this->assertFalse(FiltersParams::hasFilterParam());

        $this->app['request']->merge(['filter' => ['id==1']]);

        $this->assertTrue(FiltersParams::hasFilterParam());
        $this->assertSame(['id==1'], FiltersParams::getFilterParam());
    }
}
