<?php

use PHPUnit\Framework\TestCase;
use Taphra\DataStoreRow;

/**
 * Regression tests for DataStoreRow: array assignment applies the same
 * column casts as property assignment.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
class DataStoreRowFixTest extends TestCase
{
    public function testArrayAssignmentAppliesCasts(): void
    {
        $row = new DataStoreRow(['is_active' => true, 'views' => 1], ['is_active' => 'bool', 'views' => 'int']);

        $row['is_active'] = '0';
        $row['views']     = '42';

        $this->assertFalse($row['is_active']);
        $this->assertSame(42, $row['views']);
    }

    public function testArrayAndPropertyAssignmentAgree(): void
    {
        $casts = ['meta' => 'json'];
        $a = new DataStoreRow([], $casts);
        $b = new DataStoreRow([], $casts);

        $a['meta'] = '{"k":1}';
        $b->meta   = '{"k":1}';

        $this->assertSame(['k' => 1], $a['meta']);
        $this->assertSame($b->meta, $a['meta']);
    }

    public function testUncastColumnAndAppendAreUnchanged(): void
    {
        $row = new DataStoreRow([], ['views' => 'int']);
        $row['title'] = '42';
        $row[]        = 'appended';

        $this->assertSame('42', $row['title']);
        $this->assertSame('appended', $row[0]);
    }
}
