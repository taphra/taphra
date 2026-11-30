<?php

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Taphra\Http\WhoopsMiddleware;
use Taphra\QueryLog;

/**
 * The SQL Queries and Query Stats panels were filled when the middleware set
 * up the error page, before the request ran: the queries of the request
 * that failed never showed.
 */
class WhoopsMiddlewareFixTest extends TestCase
{
    public function testTheQueryPanelsShowQueriesRunAfterTheSetUp(): void
    {
        $wasEnabled = QueryLog::isEnabled();
        QueryLog::reset();
        QueryLog::enable();
        try {
            $page = new \Whoops\Handler\PrettyPageHandler();
            (new ReflectionMethod(WhoopsMiddleware::class, 'addDataPanels'))
                ->invoke(new WhoopsMiddleware(true), $page, new ServerRequest('GET', '/orders/7'));

            // The request runs its query after the panels were set up, then fails.
            QueryLog::record('SELECT * FROM orders WHERE id = 7', 1.5);

            $tables = $page->getDataTables();
            $this->assertArrayHasKey('SQL Queries', $tables);
            $this->assertArrayHasKey('Query Stats', $tables);
            $this->assertContains('SELECT * FROM orders WHERE id = 7', $tables['SQL Queries']());
            $this->assertSame(1, $tables['Query Stats']()['Total queries']);
        } finally {
            QueryLog::reset();
            if (!$wasEnabled) {
                QueryLog::disable();
            }
        }
    }
}
