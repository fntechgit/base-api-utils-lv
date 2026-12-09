<?php namespace Tests\Pagination;

use Libs\ModelSerializers\IModelSerializable;
use Libs\ModelSerializers\IModelSerializer;
use Libs\ModelSerializers\ISerializerRegistry;
use Tests\TestCase;
use utils\PagingInfo;
use utils\PagingResponse;

final class PagingTest extends TestCase
{
    public function testPagingInfoOffsetAndLastPage(): void
    {
        $paging = new PagingInfo(3, 10);

        $this->assertSame(20, $paging->getOffset());
        $this->assertSame(10, $paging->getLastPage(95));
    }

    public function testTotalPagesAndMoreItems(): void
    {
        $response = new PagingResponse(95, 10, 9, 10, []);
        $this->assertSame(10, $response->getTotalPages());
        $this->assertTrue($response->hasMoreItems());

        $last = new PagingResponse(95, 10, 10, 10, []);
        $this->assertFalse($last->hasMoreItems());

        $this->assertSame(0, (new PagingResponse(95, 0, 1, 1, []))->getTotalPages());
    }

    public function testToArraySerializesModelsThroughTheBoundRegistry(): void
    {
        $registry = new class implements ISerializerRegistry {
            public array $types = [];

            public function getSerializer($object, $type = self::SerializerType_Public)
            {
                $this->types[] = $type;

                return new class($object) implements IModelSerializer {
                    public function __construct(private object $model)
                    {
                    }

                    public function serialize($expand = null, array $fields = [], array $relations = [], array $params = [])
                    {
                        return [
                            'id' => $this->model->id,
                            'expand' => $expand,
                            'fields' => $fields,
                            'relations' => $relations,
                            'params' => $params,
                        ];
                    }
                };
            }
        };
        $this->app->instance(ISerializerRegistry::class, $registry);

        $model = new class implements IModelSerializable {
            public int $id = 7;
        };
        $response = new PagingResponse(3, 10, 1, 1, [$model, ['raw' => true], 'plain']);

        $this->assertSame(
            [
                'total' => 3,
                'per_page' => 10,
                'current_page' => 1,
                'last_page' => 1,
                'data' => [
                    [
                        'id' => 7,
                        'expand' => 'summit',
                        'fields' => ['id'],
                        'relations' => ['tags'],
                        'params' => ['p' => 1],
                    ],
                    ['raw' => true],
                    'plain',
                ],
            ],
            $response->toArray('summit', ['id'], ['tags'], ['p' => 1], 'ADMIN')
        );
        $this->assertSame(['ADMIN'], $registry->types);

        $response->toArray();
        $this->assertSame(['ADMIN', 'PUBLIC'], $registry->types);
    }

    public function testToArrayNeedsNoRegistryForPlainItems(): void
    {
        $response = new PagingResponse(2, 10, 1, 1, [['id' => 1], ['id' => 2]]);

        $this->assertSame([['id' => 1], ['id' => 2]], $response->toArray()['data']);
    }
}
