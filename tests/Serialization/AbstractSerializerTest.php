<?php namespace Tests\Serialization;

use DateTime;
use Illuminate\Support\Facades\Log;
use Libs\ModelSerializers\AbstractSerializer;
use libs\oauth2\IBaseResourceServerContext;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SerializationFixtures\Company;
use Tests\SerializationFixtures\FakeResourceServerContext;
use Tests\SerializationFixtures\IOpenStackIdResourceServerContext;
use Tests\SerializationFixtures\ISummitApiResourceServerContext;
use Tests\SerializationFixtures\MagicSpeaker;
use Tests\SerializationFixtures\MagicSpeakerSerializer;
use Tests\SerializationFixtures\Speaker;
use Tests\SerializationFixtures\SpeakerAdminSerializer;
use Tests\SerializationFixtures\SpeakerSerializer;
use Tests\TestCase;

final class AbstractSerializerTest extends TestCase
{
    private function john(): Speaker
    {
        return new Speaker(
            id: 1,
            first_name: 'John',
            email: 'john.doe@example.com',
            active: true,
            created: new DateTime('@1700000000'),
            rate: 4.567,
            price: 10.4567,
            color: 'ff0000',
            pic_url: 'https://cdn.example.com/mi foto.jpg',
            tags: ['a', 'b'],
            company: new Company(5, 'Acme'),
        );
    }

    public function testEachMappingAppliesItsFormatter(): void
    {
        $values = (new SpeakerSerializer($this->john(), new FakeResourceServerContext()))->serialize();

        $this->assertSame([
            'id'         => 1,
            'first_name' => 'John',
            'email'      => 'john****@example.com',
            'active'     => true,
            'created'    => 1700000000,
            'rate'       => 4.57,
            'price'      => 10.457,
            'color'      => '#ff0000',
            'pic_url'    => 'https://cdn.example.com/mi%20foto.jpg',
            'tags'       => ['a', 'b'],
            'company_id' => 5,
        ], $values);
    }

    public function testFormattersOnEmptyValues(): void
    {
        $values = (new SpeakerSerializer(new Speaker(2, 'Ann'), new FakeResourceServerContext()))->serialize();

        $this->assertNull($values['created']);
        $this->assertSame(0.0, $values['rate']);
        $this->assertSame(0.0, $values['price']);
        $this->assertSame('#f0f0ee', $values['color']);
        $this->assertNull($values['pic_url']);
        $this->assertSame([], $values['tags']);
        $this->assertNull($values['company_id']);
    }

    public function testFieldsKeepOnlyTheRequestedFirstLevelFields(): void
    {
        $values = (new SpeakerSerializer($this->john(), new FakeResourceServerContext()))
            ->serialize(null, ['id', 'first_name', 'company.name']);

        $this->assertSame(['id' => 1, 'first_name' => 'John'], $values);
    }

    public function testMappingsFieldsAndRelationsMergeUpTheHierarchy(): void
    {
        Log::spy();
        $serializer = new SpeakerAdminSerializer($this->john(), new FakeResourceServerContext());

        // the subclass's allowed fields pick from the parent's mappings and its own
        $this->assertSame([
            'id'            => 1,
            'first_name'    => 'John',
            'contact_email' => 'blank@blank.com',
            'broken'        => null,
            'missing'       => null,
        ], $serializer->serialize());
        $this->assertSame(['talks', 'notes'], array_values(array_unique($serializer->getAllowedRelations())));
        $this->assertSame(
            ['id', 'first_name', 'contact_email', 'broken', 'missing'],
            array_values(array_unique($serializer->getAllowedFields()))
        );
    }

    public function testAGetterThatThrowsGivesNullAndALogWarning(): void
    {
        Log::spy();

        $values = (new SpeakerAdminSerializer($this->john(), new FakeResourceServerContext()))
            ->serialize(null, ['id', 'broken']);

        $this->assertSame(['id' => 1, 'broken' => null], $values);
        // as in summit-api, a getter that throws is tried again as a dynamic getter, so it logs twice
        Log::shouldHaveReceived('warning')
            ->withArgs(fn($message) => $message instanceof \RuntimeException && $message->getMessage() === 'broken getter')
            ->twice();
    }

    public function testAnAttributeWithNoGetterGivesNullAndALogWarning(): void
    {
        Log::spy();

        $values = (new SpeakerAdminSerializer($this->john(), new FakeResourceServerContext()))
            ->serialize(null, ['id', 'missing']);

        $this->assertSame(['id' => 1, 'missing' => null], $values);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn($message) => is_string($message)
                && str_contains($message, Speaker::class . ' has no getter for attribute Missing'))
            ->once();
    }

    public function testAGetterServedByCallIsUsed(): void
    {
        $values = (new MagicSpeakerSerializer(new MagicSpeaker(), new FakeResourceServerContext()))->serialize();

        $this->assertSame(['id' => 9, 'nickname' => 'neo'], $values);
    }

    public function testBothApplicationsContextsExtendTheSharedInterface(): void
    {
        // loading them fails if a redeclared signature is incompatible with the package interface
        $this->assertTrue(is_subclass_of(ISummitApiResourceServerContext::class, IBaseResourceServerContext::class));
        $this->assertTrue(is_subclass_of(IOpenStackIdResourceServerContext::class, IBaseResourceServerContext::class));
    }

    public static function expandByPrefix(): array
    {
        return [
            'children of the prefix'         => ['company.owner,company.tags,talks', 'company', '', 'owner,tags'],
            'lower cased and trimmed'        => [' Company.Owner ', 'company', '', 'owner'],
            'an asterisk reaches every child' => ['*all,company.owner', 'company', '', '*all,owner'],
            'default appended'               => ['company.owner', 'company', 'tags', 'owner,tags'],
            'default alone'                  => ['talks', 'company', 'tags', 'tags'],
            'empty'                          => ['', 'company', 'tags', ''],
            'null'                           => [null, 'company', '', ''],
        ];
    }

    #[DataProvider('expandByPrefix')]
    public function testFilterExpandByPrefix(?string $expand, string $prefix, string $default, string $expected): void
    {
        $this->assertSame($expected, AbstractSerializer::filterExpandByPrefix($expand, $prefix, $default));
    }

    public function testFilterFieldsByPrefix(): void
    {
        $this->assertSame(
            ['name', 'owner.id'],
            AbstractSerializer::filterFieldsByPrefix(['id', 'company.name', 'Company.Owner.Id', 'talks.title'], 'company')
        );
        $this->assertSame([], AbstractSerializer::filterFieldsByPrefix([], 'company'));
    }

    public function testBuildMapping(): void
    {
        $this->assertSame('id:json_int', AbstractSerializer::buildMapping('id', AbstractSerializer::IntType));
        $this->assertSame(
            'email:json_null_email',
            AbstractSerializer::buildMapping('email', AbstractSerializer::NullEmailType)
        );

        $this->expectException(\InvalidArgumentException::class);
        AbstractSerializer::buildMapping('id', 'json_unknown');
    }

    public function testCsvLabel(): void
    {
        $this->assertSame('hello\, world', AbstractSerializer::getCSVLabel(' Hello, World '));
        $this->assertSame('name', AbstractSerializer::getCSVLabel("\u{00A0}Name\u{00A0}"));
        $this->assertSame('bold label', AbstractSerializer::getCSVLabel('<b>Bold</b> Label'));
        $this->assertSame('r&d', AbstractSerializer::getCSVLabel('R&amp;D'));
        $this->assertSame('name', AbstractSerializer::getCSVLabel('Name&nbsp;'));
    }

    public function testCsvLabelKeepsMultibyteCharactersAtTheEnds(): void
    {
        // 'à' is C3 A0 and '°' is C2 B0: trimming bytes 0xC2 and 0xA0 one by one would split them
        $this->assertSame('città', AbstractSerializer::getCSVLabel('Città'));
        $this->assertSame('° grados', AbstractSerializer::getCSVLabel('° grados'));
        $this->assertSame('šport', AbstractSerializer::getCSVLabel('šport'));
    }
}
