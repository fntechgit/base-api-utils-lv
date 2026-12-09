<?php namespace Tests\Serialization;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Request as RequestFacade;
use Libs\ModelSerializers\SerializerUtils;
use Tests\TestCase;

final class SerializerUtilsTest extends TestCase
{
    private function withQuery(array $query): void
    {
        $this->app->instance('request', Request::create('/api/v1/speakers', 'GET', $query));
        RequestFacade::clearResolvedInstance('request');
    }

    public function testReadsExpandFieldsAndRelationsFromTheRequest(): void
    {
        $this->withQuery(['expand' => 'company,talks', 'fields' => 'id,first_name', 'relations' => 'talks']);

        $this->assertSame('company,talks', SerializerUtils::getExpand());
        $this->assertSame(['id', 'first_name'], SerializerUtils::getFields());
        $this->assertSame(['talks'], SerializerUtils::getRelations());
    }

    public function testDefaultsWhenTheRequestHasNone(): void
    {
        $this->withQuery([]);

        $this->assertSame('', SerializerUtils::getExpand());
        $this->assertSame([], SerializerUtils::getFields());
        $this->assertSame([], SerializerUtils::getRelations());
    }
}
