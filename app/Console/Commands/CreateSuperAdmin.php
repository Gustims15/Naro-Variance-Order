<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Auth\UserAccountInput;
use App\Support\Auth\UserAccounts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

#[Signature('nora:create-super-admin')]
#[Description('Provision the first Super Admin on a verified empty NORA-PPC database')]
class CreateSuperAdmin extends Command
{
    public function handle(UserAccounts $accounts): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Provisioning membutuhkan terminal interaktif dengan input password tersembunyi.');

            return self::FAILURE;
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlsrv' || (new User)->getConnection() !== $connection
            || $connection->getConfig('trust_server_certificate') !== 'no') {
            $this->error('Koneksi database tujuan tidak memenuhi syarat provisioning.');

            return self::FAILURE;
        }

        try {
            $target = $connection->selectOne(<<<'SQL'
                SELECT DB_NAME() AS [db], CAST(SERVERPROPERTY('InstanceName') AS varchar(50)) AS [instance],
                    CAST(SERVERPROPERTY('ProductMajorVersion') AS int) AS [major], ORIGINAL_LOGIN() AS [operator],
                    local_tcp_port AS [port], encrypt_option AS [tls], auth_scheme AS [scheme]
                FROM sys.dm_exec_connections WHERE session_id = @@SPID
                SQL, [], false);
            $allowedDatabases = ['Nora_ppc', 'Nora_ppc_BF05_Test'];
            if (app()->environment('testing') && getenv('NORA_BF08_SQL_TEST') === '1') {
                $allowedDatabases[] = 'Nora_ppc_BF08_Test';
            }
            if ($target === null || ! in_array($target->db, $allowedDatabases, true)
                || $target->instance !== 'SQL2022' || (int) $target->major !== 16 || (int) $target->port !== 14333
                || trim($target->tls) !== 'TRUE' || ! in_array(trim($target->scheme), ['KERBEROS', 'NTLM'], true)) {
                throw new RuntimeException('Target cannot be verified.');
            }
            $context = new AuditContext((string) $target->operator);
        } catch (RuntimeException|InvalidArgumentException) {
            $this->error('Database tujuan atau identitas operator Windows tidak dapat diverifikasi.');

            return self::FAILURE;
        }

        $this->info("Tujuan: {$target->instance}:{$target->port} / {$target->db}");
        if ($this->ask('Ketik nama database tujuan untuk konfirmasi') !== $target->db) {
            $this->error('Nama database tidak cocok. Provisioning dibatalkan.');

            return self::FAILURE;
        }

        try {
            $input = Validator::make([
                'username' => trim((string) $this->ask('Username')),
                'nik' => trim((string) $this->ask('NIK')),
                'full_name' => trim((string) $this->ask('Full Name')),
                'password' => $this->secret('Password', false),
                'password_confirmation' => $this->secret('Confirm Password', false),
            ], UserAccountInput::identityRules() + ['password' => UserAccountInput::passwordRules()])->validate();

            $accounts->bootstrap($context, $input);
        } catch (ValidationException $exception) {
            foreach ($exception->validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        } catch (RuntimeException) {
            $this->error('Provisioning gagal. Periksa dukungan input tersembunyi dan koneksi database.');

            return self::FAILURE;
        }

        $this->info('Akun Super Admin pertama berhasil dibuat.');

        return self::SUCCESS;
    }
}
