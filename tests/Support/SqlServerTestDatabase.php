<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\EloquentModelFoundationTest;

final class SqlServerTestDatabase
{
    public const string NAME = 'Nora_ppc_Test';

    public static function configure(bool $restricted = false): Connection
    {
        if (! app()->environment('testing') || app()->configurationIsCached()) {
            throw new RuntimeException('SQL Server tests require the uncached testing environment.');
        }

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
            self::verify($connection, $restricted);
        }

        return DB::connection();
    }

    public static function verify(Connection $connection, bool $restricted = false): void
    {
        if ($connection->getDriverName() !== 'sqlsrv'
            || $connection->getConfig('database') !== self::NAME
            || $connection->getConfig('host') !== 'tcp:[::1]'
            || (int) $connection->getConfig('port') !== 14333
            || $connection->getConfig('encrypt') !== 'yes'
            || $connection->getConfig('trust_server_certificate') !== 'no'
            || $connection->getConfig('username') || $connection->getConfig('password') || $connection->getConfig('url')
            || $connection->getConfig('read') || $connection->getConfig('write')) {
            throw new RuntimeException('Unsafe test database configuration.');
        }

        $identityQuery = $restricted ? <<<'SQL'
            SELECT DB_NAME() AS [db], CONVERT(varchar(30), SERVERPROPERTY('InstanceName')) AS instance,
                CONVERT(int, SERVERPROPERTY('ProductMajorVersion')) AS major,
                CONVERT(int, CONNECTIONPROPERTY('local_tcp_port')) AS port,
                CONVERT(varchar(20), CONNECTIONPROPERTY('auth_scheme')) AS auth_scheme
            SQL : <<<'SQL'
            SELECT DB_NAME() AS [db], CONVERT(varchar(30), SERVERPROPERTY('InstanceName')) AS instance,
                CONVERT(int, SERVERPROPERTY('ProductMajorVersion')) AS major,
                local_tcp_port AS port, encrypt_option AS tls
            FROM sys.dm_exec_connections WHERE session_id = @@SPID AND net_transport = 'TCP'
            SQL;
        $target = $connection->selectOne($identityQuery, [], false);
        if ($target === null || $target->db !== self::NAME || $target->instance !== 'SQL2022'
            || (int) $target->major !== 16 || (int) $target->port !== 14333
            || ($restricted ? ! in_array(trim($target->auth_scheme), ['NTLM', 'KERBEROS'], true) : trim($target->tls) !== 'TRUE')) {
            throw new RuntimeException('Unexpected test SQL Server identity.');
        }
    }
}
