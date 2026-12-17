<?php

namespace Tests\Unit;

use App\Support\Exports\WeeklyEndpointVariance;
use PHPUnit\Framework\TestCase;

final class WeeklyEndpointVarianceTest extends TestCase
{
    private function endpoints(): array
    {
        return WeeklyEndpointVariance::endpoints([
            ['SnapshotVersionId'=>40,'SnapshotDate'=>'2026-11-16','ActualUntilDate'=>'2026-11-16'],
            ['SnapshotVersionId'=>36,'SnapshotDate'=>'2026-10-19','ActualUntilDate'=>'2026-10-19'],
            ['SnapshotVersionId'=>37,'SnapshotDate'=>'2026-10-26','ActualUntilDate'=>'2026-10-26'],
        ]);
    }

    private function row(int $version, ?string $qty, string $sr = '2026-10-26', string $etd = '2026-11-09', int $productId = 1, bool $order = true): array
    {
        return ['SnapshotVersionId'=>$version,'ProductId'=>$productId,'SrIssueDate'=>$sr,
            '_column'=>json_encode($etd, JSON_THROW_ON_ERROR),'_isOrder'=>$order,'OriginalQty'=>$qty,
            'Family'=>'BODY','CvCode'=>'S12'];
    }

    private function compare(array $rows, ?array $endpoints = null): array
    {
        $state = [];
        $endpoints ??= $this->endpoints();
        foreach ($rows as $row) {
            WeeklyEndpointVariance::record($state, $row, $endpoints);
        }

        return array_values(WeeklyEndpointVariance::summarize($state, $endpoints));
    }

    public function test_actual_revision_uses_first_and_last_pinned_values(): void
    {
        self::assertSame(['first'=>36,'last'=>40,'actual_until'=>'2026-11-16'], $this->endpoints());
        $result = $this->compare([$this->row(36,'40'),$this->row(37,'260'),$this->row(40,'340')])[0];
        self::assertSame('300.000',$result['delta']);
        self::assertSame('7.5',$result['percent']); // Excel fraction: 750%
        self::assertSame(json_encode('2026-11-09'),$result['key']);
    }

    public function test_zero_denominator_missing_duplicate_and_forecast_rules(): void
    {
        $zero = $this->compare([$this->row(36,'0'),$this->row(40,'20')])[0];
        self::assertSame('20.000',$zero['delta']);
        self::assertSame('N/A',$zero['percent']);

        foreach ([
            [$this->row(37,'260'),$this->row(40,'340')], // no first endpoint
            [$this->row(36,'40'),$this->row(40,null)], // unknown latest
            [$this->row(36,'40'),$this->row(40,'340'),$this->row(40,'340')], // duplicate
            [$this->row(36,'40'),$this->row(40,null,order:false)], // comparison-only, never raw Qty
            [$this->row(36,'40'),$this->row(40,'340','2026-10-26','2026-11-16')], // ETD changed
        ] as $rows) {
            foreach ($this->compare($rows) as $result) {
                self::assertSame('N/A',$result['delta']);
                self::assertSame('N/A',$result['percent']);
            }
        }

        $forecast = $this->compare([
            $this->row(36,'10','2026-11-23','2026-12-07'),
            $this->row(40,'20','2026-11-23','2026-12-07'),
        ])[0];
        self::assertNull($forecast['delta']);
        self::assertNull($forecast['percent']);
    }

    public function test_single_snapshot_and_duplicate_product_do_not_create_variance(): void
    {
        $single = $this->compare([$this->row(40,'340')],['first'=>40,'last'=>40,'actual_until'=>'2026-11-16'])[0];
        self::assertSame('N/A',$single['delta']);
        $differentProducts = $this->compare([
            $this->row(36,'40'),$this->row(40,'340'),
            $this->row(40,'5','2026-11-02','2026-11-16',2),
        ]);
        self::assertSame('N/A',$differentProducts[0]['delta']);
    }
}
