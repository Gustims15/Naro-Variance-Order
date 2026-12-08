<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\EloquentModelFoundationTest;

final class CvTestDatabase
{
    public const string NAME = 'Nora_ppc_BF08_Test';

    public static function configure(): Connection
    {
        config([
            'database.default' => 'sqlsrv',
            'database.connections.sqlsrv.database' => self::NAME,
            'database.connections.sqlsrv.url' => null,
        ]);
        DB::purge('sqlsrv');
        Schema::clearResolvedInstance('db.schema');

        $connections = [
            DB::connection(),
            Schema::getConnection(),
            DB::table('dbo.migrations')->getConnection(),
            ...array_map(
                fn (array $mapping): Connection => (new $mapping[0])->getConnection(),
                iterator_to_array(EloquentModelFoundationTest::modelMappings()),
            ),
        ];
        foreach ($connections as $connection) {
            self::verify($connection);
        }

        return DB::connection();
    }

    public static function verify(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'sqlsrv'
            || $connection->getConfig('database') !== self::NAME
            || $connection->getConfig('host') !== 'tcp:[::1]'
            || (int) $connection->getConfig('port') !== 14333
            || $connection->getConfig('encrypt') !== 'yes'
            || $connection->getConfig('trust_server_certificate') !== 'no'
            || $connection->getConfig('read') || $connection->getConfig('write')) {
            throw new RuntimeException('Unsafe BF-08 test configuration.');
        }

        $target = $connection->selectOne(<<<'SQL'
            SELECT DB_NAME() AS [db], CONVERT(varchar(30), SERVERPROPERTY('InstanceName')) AS instance,
                CONVERT(int, SERVERPROPERTY('ProductMajorVersion')) AS major,
                local_tcp_port AS port, encrypt_option AS tls
            FROM sys.dm_exec_connections WHERE session_id = @@SPID AND net_transport = 'TCP'
            SQL, [], false);
        if ($target === null || $target->db !== self::NAME || $target->instance !== 'SQL2022'
            || (int) $target->major !== 16 || (int) $target->port !== 14333 || trim($target->tls) !== 'TRUE') {
            throw new RuntimeException('Unexpected BF-08 SQL Server identity.');
        }
    }
}
