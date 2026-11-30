<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\DataStoreCollection;
use Taphra\DataStoreRow;

/**
 * A collection encodes as a JSON list of its rows, the same through
 * json_encode() and toJson() (json_encode() used to give {}).
 */
#[Group('unit')]
class DataStoreCollectionJsonTest extends TestCase
{
    public function testJsonEncodeAndToJsonGiveTheRows(): void
    {
        $collection = new DataStoreCollection([
            5 => new DataStoreRow(['id' => 1, 'title' => 'first']),
            9 => ['id' => 2, 'title' => 'second'],
        ]);

        $expected = '[{"id":1,"title":"first"},{"id":2,"title":"second"}]';
        $this->assertSame($expected, json_encode($collection));
        $this->assertSame($expected, $collection->toJson());
        $this->assertSame(json_encode(['rows' => json_decode($expected)]), json_encode(['rows' => $collection]), 'nested in a response');
    }

    public function testAnEmptyCollectionIsAnEmptyList(): void
    {
        $this->assertSame('[]', json_encode(new DataStoreCollection()));
        $this->assertSame('[]', (new DataStoreCollection())->toJson());
    }

    public function testToJsonTakesJsonFlags(): void
    {
        $collection = new DataStoreCollection([['path' => 'a/b', 'name' => 'é']]);

        $this->assertSame('[{"path":"a/b","name":"é"}]', $collection->toJson(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
