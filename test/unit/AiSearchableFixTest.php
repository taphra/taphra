<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;
use Taphra\Ai\AiException;

/**
 * AiSearchable::semanticSearch() when the query cannot be embedded: the
 * provider's exception is thrown, instead of returning records that were
 * never ranked as if they were the search results.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class AiSearchableFixTest extends TestCase
{
    private function fakeProvider(?\Throwable $fail): void
    {
        $provider = new class($fail) implements \Taphra\Ai\ProviderInterface {
            public function __construct(private ?\Throwable $fail) {}
            public function complete(array $messages, array $options = []): array { return ['content' => '']; }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = [])
            {
                if ($this->fail !== null) {
                    throw $this->fail;
                }
                return [1.0, 0.0];
            }
            public function getName(): string { return 'aisearchfix'; }
            public function withOutputSchema(array $schema): \Taphra\Ai\ProviderInterface { return $this; }
            public function withTools(array $tools): \Taphra\Ai\ProviderInterface { return $this; }
        };
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['aisearchfix' => $provider]);
    }

    protected function tearDown(): void
    {
        AI::reset();
    }

    public function testAFailedQueryEmbeddingIsThrownNotAnsweredWithUnrankedRecords(): void
    {
        $this->fakeProvider(new AiException('embeddings are down'));
        $store = new AiSearchableFixStore();

        try {
            $store->semanticSearch('machine learning', 2);
            $this->fail('semanticSearch() returned results without ranking them.');
        } catch (AiException $e) {
            $this->assertSame('embeddings are down', $e->getMessage());
        }
        $this->assertSame(0, $store->finds);
    }

    public function testRecordsAreStillRankedBySimilarity(): void
    {
        $this->fakeProvider(null);
        $store = new AiSearchableFixStore();

        $hits = $store->semanticSearch('machine learning', 2);

        $this->assertSame([2, 1], array_column($hits, 'id'));
    }
}

/** The members of a DataStore that AiSearchable uses, without a database. */
class AiSearchableFixStore
{
    use \Taphra\Ai\Traits\AiSearchable;

    public array $activeRecord = [];
    public string $objectName = 'aisearchfix';
    public int $finds = 0;
    protected $embeddableColumns = ['title'];
    protected $embeddingProvider = 'aisearchfix';

    public function find(...$args): object
    {
        $this->finds++;
        return new class {
            public function toArray(): array
            {
                return [
                    ['id' => 1, 'title' => 'far',  'embedding_json' => '[0, 1]'],
                    ['id' => 2, 'title' => 'near', 'embedding_json' => '[1, 0]'],
                ];
            }
        };
    }

    public function getPrimaryKey(): array
    {
        return ['id' => 'int'];
    }
}
