<?php

use App\Support\Exports\ExportDataProvider;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

final class ExportMaterializationTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::clearResolvedInstances();
    }

    private function stream(PDO $pdo, int $size): Generator
    {
        DB::swap(new class($pdo)
        {
            public function __construct(private PDO $pdo) {}

            public function connection(): SqlServerConnection
            {
                return new SqlServerConnection($this->pdo);
            }
        });

        return (new ReflectionMethod(ExportDataProvider::class, 'materializedBatches'))
            ->invoke(new ExportDataProvider, [], $size);
    }

    public function test_stream_preserves_null_zero_and_duplicate_rows_with_one_execution(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->willReturn(true);
        $statement->method('columnCount')->willReturn(2);
        $statement->method('fetch')->willReturnOnConsecutiveCalls(
            (object) ['Qty' => null, 'Code' => '001'],
            (object) ['Qty' => '0.000', 'Code' => '001'],
            (object) ['Qty' => '0.000', 'Code' => '001'], false,
        );
        $statement->expects(self::once())->method('closeCursor')->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);
        $pdo->expects(self::once())
            ->method('exec')
            ->with(self::callback(static function (string $sql): bool {
                $prefix = 'DROP TABLE IF EXISTS ';

                if (! str_starts_with($sql, $prefix)) {
                    return false;
                }

                $tables = array_map(
                    'trim',
                    explode(',', substr($sql, strlen($prefix)))
                );

                return in_array('#ExportResult', $tables, true);
            }))
            ->willReturn(0);
        $batches = iterator_to_array($this->stream($pdo, 2));
        self::assertCount(2, $batches);
        self::assertCount(2, $batches[0]);
        self::assertNull($batches[0][0]->Qty);
        self::assertSame('0.000', $batches[0][1]->Qty);
        self::assertEquals($batches[0][1], $batches[1][0]);
        self::assertSame('001', $batches[1][0]->Code);
    }

    public function test_consumer_failure_closes_result_and_drops_temporary_tables(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('columnCount')->willReturn(1);
        $statement->method('fetch')->willReturn((object) ['Qty' => '1.000']);
        $statement->expects(self::once())->method('closeCursor')->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $pdo->expects(self::once())->method('exec')->willReturn(0);
        $stream = $this->stream($pdo, 1);
        self::assertCount(1, $stream->current());
        unset($stream);
    }

    public function test_sql_failure_still_cleans_up_partial_materialization(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willThrowException(new PDOException('test failure'));
        $statement->expects(self::once())->method('closeCursor')->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        $pdo->expects(self::once())->method('exec')->willReturn(0);
        $this->expectException(PDOException::class);
        iterator_to_array($this->stream($pdo, 1));
    }
}
