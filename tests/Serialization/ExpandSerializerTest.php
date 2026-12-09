<?php namespace Tests\Serialization;

use Doctrine\Common\Collections\ArrayCollection;
use Libs\ModelSerializers\ISerializerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SerializationFixtures\Company;
use Tests\SerializationFixtures\FakeRegistry;
use Tests\SerializationFixtures\FakeResourceServerContext;
use Tests\SerializationFixtures\Speaker;
use Tests\SerializationFixtures\SpeakerSerializer;
use Tests\SerializationFixtures\Talk;
use Tests\TestCase;

/**
 * Expand mappings serialize related entities through the registry the application binds to
 * ISerializerRegistry.
 */
final class ExpandSerializerTest extends TestCase
{
    private FakeResourceServerContext $context;

    private FakeRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context = new FakeResourceServerContext();
        $this->registry = new FakeRegistry($this->context);
        $this->app->instance(ISerializerRegistry::class, $this->registry);
    }

    private function serialize(Speaker $speaker, ?string $expand, array $fields = [], array $relations = [], array $params = []): array
    {
        return (new SpeakerSerializer($speaker, $this->context))->serialize($expand, $fields, $relations, $params);
    }

    public function testOne2ManyReplacesTheIdWithTheSerializedEntity(): void
    {
        $speaker = new Speaker(1, 'John', company: new Company(5, 'Acme'));

        $this->assertSame(
            ['id' => 1, 'company' => ['id' => 5, 'name' => 'Acme']],
            $this->serialize($speaker, 'company', ['id', 'company_id'])
        );
        $this->assertSame([[Company::class, 'PUBLIC']], $this->registry->lookups);
    }

    public function testOne2ManyKeepsTheIdWhenThereIsNoEntity(): void
    {
        $this->assertSame(
            ['id' => 1, 'company_id' => null],
            $this->serialize(new Speaker(1, 'John'), 'company', ['id', 'company_id'])
        );
        $this->assertSame([], $this->registry->lookups);
    }

    public function testOne2ManyPassesTheChildFieldsAndTheSerializerType(): void
    {
        $speaker = new Speaker(1, 'John', company: new Company(5, 'Acme', 1234.567));

        $this->assertSame(
            ['id' => 1, 'company' => ['name' => 'Acme', 'revenue' => 1234.57]],
            $this->serialize($speaker, 'company_admin', ['id', 'company.name', 'company.revenue'])
        );
        $this->assertSame([[Company::class, 'ADMIN']], $this->registry->lookups);
    }

    public function testExpandTrimsALeadingAsteriskAndIgnoresUnknownRelations(): void
    {
        $speaker = new Speaker(1, 'John', company: new Company(5, 'Acme'));

        $this->assertSame(
            ['id' => 1, 'company' => ['id' => 5, 'name' => 'Acme']],
            $this->serialize($speaker, '*company,unknown', ['id'])
        );
    }

    public static function talkCollections(): array
    {
        $talks = static fn() => [new Talk(1, 'Keynote'), new Talk(2, 'Panel')];

        return [
            'array'                => [static fn() => $talks()],
            'doctrine collection'  => [static fn() => new ArrayCollection($talks())],
            'illuminate collection' => [static fn() => collect($talks())],
            'generator'            => [static function () use ($talks) {
                yield from $talks();
            }],
        ];
    }

    #[DataProvider('talkCollections')]
    public function testMany2OneSerializesEachItem(callable $talks): void
    {
        $speaker = new Speaker(1, 'John', talks: $talks());

        $this->assertSame(
            ['id' => 1, 'talks' => [['id' => 1, 'title' => 'Keynote'], ['id' => 2, 'title' => 'Panel']]],
            $this->serialize($speaker, 'talks', ['id'])
        );
    }

    public function testMany2OneSkipsTheItemsItsRuleRejects(): void
    {
        $speaker = new Speaker(1, 'John', talks: [new Talk(1, 'Keynote'), new Talk(2, 'Draft', false)]);

        $this->assertSame(
            ['id' => 1, 'talks' => [['id' => 1, 'title' => 'Keynote']]],
            $this->serialize($speaker, 'talks', ['id'], [], ['published_only' => true])
        );
    }

    public function testMany2OneNeedsTheRelationWhenTheMappingVerifiesIt(): void
    {
        $speaker = new Speaker(1, 'John', talks: [new Talk(1, 'Keynote')]);

        $this->assertSame(['id' => 1], $this->serialize($speaker, 'talks', ['id'], ['notes']));
    }

    public function testMany2OneRespectsTheTestRule(): void
    {
        $speaker = new Speaker(1, 'John', active: false, talks: [new Talk(1, 'Keynote')]);

        $this->assertSame(['id' => 1], $this->serialize($speaker, 'talks', ['id']));
    }
}
