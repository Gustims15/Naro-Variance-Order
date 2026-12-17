<?php

namespace Tests\Unit;

use App\Support\Monthly\MonthlyProductOrder;
use PHPUnit\Framework\TestCase;

final class MonthlyProductOrderTest extends TestCase
{
    public function test_latest_source_order_precedes_older_products(): void
    {
        $anchors = [];
        // The first file has a different sequence and a discontinued product.
        MonthlyProductOrder::record($anchors, 'p:A', '2026-11-09', 39, 5, 1);
        MonthlyProductOrder::record($anchors, 'p:B', '2026-11-09', 39, 7, 2);
        MonthlyProductOrder::record($anchors, 'p:OLD', '2026-11-09', 39, 6, 3);
        MonthlyProductOrder::record($anchors, 'p:B', '2026-11-16', 40, 5, 4);
        MonthlyProductOrder::record($anchors, 'p:A', '2026-11-16', 40, 9, 5);
        MonthlyProductOrder::record($anchors, 'p:A', '2026-11-16', 40, 7, 6); // earlier duplicate
        MonthlyProductOrder::record($anchors, 'p:NEW', '2026-11-16', 40, 6, 7);
        MonthlyProductOrder::record($anchors, 'p:B', '2026-11-09', 39, 1, 8); // out-of-order detail
        $products = array_fill_keys(['p:A', 'p:B', 'p:OLD', 'p:NEW'], []);
        MonthlyProductOrder::sort($products, $anchors);
        self::assertSame(['p:B', 'p:NEW', 'p:A', 'p:OLD'], array_keys($products));
        self::assertSame(['2026-11-16', 40, 7, 6], $anchors['p:A']);

        // A filter removes rows, but never changes their relative order.
        $filtered = array_fill_keys(['p:A', 'p:B'], []);
        MonthlyProductOrder::sort($filtered, $anchors);
        self::assertSame(['p:B', 'p:A'], array_keys($filtered));
    }

    public function test_version_and_row_ties_have_deterministic_order(): void
    {
        $anchors = [];
        MonthlyProductOrder::record($anchors, 'p:OLD', '2026-11-16', 39, 1, 10);
        MonthlyProductOrder::record($anchors, 'p:B', '2026-11-16', 40, 5, 12);
        MonthlyProductOrder::record($anchors, 'p:A', '2026-11-16', 40, 5, 11);
        MonthlyProductOrder::record($anchors, 'p:NO_ROW', '2026-11-16', 40, null, 13);
        $products = array_fill_keys(['p:UNKNOWN', 'p:OLD', 'p:B', 'p:NO_ROW', 'p:A'], []);
        MonthlyProductOrder::sort($products, $anchors);
        self::assertSame(['p:A', 'p:B', 'p:NO_ROW', 'p:OLD', 'p:UNKNOWN'], array_keys($products));
    }
}
