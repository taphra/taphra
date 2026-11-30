<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;
use Taphra\Cache\Cache;

/**
 * AiSummarizable: a record without a primary key value is never cached
 * (records not saved yet would all share one cache entry), and
 * clearSummary() also empties the stored summary column, so the next
 * getSummary() makes a new summary instead of returning the old one.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class AiSummarizableFixTest extends TestCase
{
    private string $table;

    protected function setUp(): void
    {
        // A table name of its own per test, so cache entries never carry over.
        $this->table = 'aisumfix_' . bin2hex(random_bytes(4));
        $provider = new class implements \Taphra\Ai\ProviderInterface {
            public function complete(array $messages, array $options = []): array
            {
                return ['content' => 'Summary of ' . $messages[0]['content']];
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'aisumfix'; }
            public function withOutputSchema(array $schema): \Taphra\Ai\ProviderInterface { return $this; }
            public function withTools(array $tools): \Taphra\Ai\ProviderInterface { return $this; }
        };
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['aisumfix' => $provider]);
    }

    protected function tearDown(): void
    {
        AI::reset();
        try {
            foreach (['', '7'] as $pk) {
                Cache::getInstance()->delete('ai_summary_' . $this->table . '_' . $pk);
            }
        } catch (\Throwable $e) {
            // No cache in this environment: nothing to clean.
        }
    }

    public function testRecordsWithoutAPrimaryKeyDoNotShareACachedSummary(): void
    {
        $first  = new AiSummarizableFixStore($this->table, null, ['title' => 'first draft']);
        $second = new AiSummarizableFixStore($this->table, null, ['title' => 'second draft']);

        $this->assertSame('Summary of first draft', $first->getSummary());
        $this->assertSame('Summary of second draft', $second->getSummary());
    }

    public function testClearSummaryAlsoEmptiesTheStoredColumn(): void
    {
        $store = new AiSummarizableFixStore($this->table, 'ai_summary', [
            'id' => 7, 'title' => 'new text', 'ai_summary' => 'Old summary',
        ]);

        $store->clearSummary();

        $this->assertSame([[['ai_summary' => ''], $this->table]], $store->connectionManager->updates);
        $this->assertSame('', $store->activeRecord['ai_summary']);
        $this->assertSame('Summary of new text', $store->getSummary());
    }
}

/** The members of a DataStore that AiSummarizable uses, without a database. */
class AiSummarizableFixStore
{
    use \Taphra\Ai\Traits\AiSummarizable;

    public array $activeRecord;
    public string $objectName;
    public AiSummarizableFixConnection $connectionManager;
    protected $summarizableColumns = ['title'];
    protected $summaryColumn;
    protected $summaryPrompt = '{text}';
    protected $summaryProvider = 'aisumfix';

    public function __construct(string $objectName, ?string $summaryColumn, array $record)
    {
        $this->objectName        = $objectName;
        $this->summaryColumn     = $summaryColumn;
        $this->activeRecord      = $record;
        $this->connectionManager = new AiSummarizableFixConnection();
    }

    public function getPrimaryKey(): array
    {
        return ['id' => 'int'];
    }
}

/** Records the updates the trait sends to the connection. */
class AiSummarizableFixConnection
{
    /** @var list<array{0: array, 1: string}> */
    public array $updates = [];

    public function update(\Taphra\Criteria $criteria, array $values, string $table, array $extra): void
    {
        $this->updates[] = [$values, $table];
    }
}
