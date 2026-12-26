<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\DbPullProdCommand;
use App\Models\Company;
use App\Models\User;
use App\Support\DatabaseSnapshotHelper;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseSnapshotCommandsTest extends TestCase
{
    use DatabaseTruncation;

    private string $tempDir;

    private string $tempImportDb = 'erpkopibooth_snapshot_dbg';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->tempDir = storage_path('framework/testing/snapshots_'.uniqid());
        if (! is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        try {
            $cfg = DatabaseSnapshotHelper::mysqlConfig();
            $pdo = DatabaseSnapshotHelper::connectPdo($cfg);
            $pdo->exec("DROP DATABASE IF EXISTS `{$this->tempImportDb}`");
        } catch (\Throwable) {
            // Ignore cleanup errors if DB connection wasn't used.
        }

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_db_snapshot_exports_gzipped_sql_excluding_transient_data_by_default(): void
    {
        $company = Company::create([
            'name' => 'PT Uji Snapshot',
            'code' => 'SNAP01',
            'type' => 'holding',
        ]);

        User::create([
            'name' => 'Admin Snapshot',
            'username' => 'admin',
            'password' => 'ProdSecret#99',
            'is_active' => true,
        ]);

        DB::table('sessions')->insert([
            'id' => 'sess_prod_only',
            'payload' => base64_encode('secret-session'),
            'last_activity' => time(),
        ]);

        $outputPath = $this->tempDir.DIRECTORY_SEPARATOR.'test-snap.sql.gz';

        $this->artisan('db:snapshot', ['--output' => $outputPath])
            ->assertExitCode(0);

        $this->assertFileExists($outputPath);
        $this->assertSame("\x1f\x8b", file_get_contents($outputPath, false, null, 0, 2));

        $sql = implode('', gzfile($outputPath) ?: []);
        $this->assertStringContainsString('CREATE TABLE `sessions`', $sql);
        $this->assertStringContainsString('PT Uji Snapshot', $sql);
        $this->assertStringNotContainsString('sess_prod_only', $sql);
        $this->assertNotNull($company->id);
    }

    public function test_db_import_snapshot_restores_data_strips_mariadb_sandbox_and_resets_admin_password(): void
    {
        $company = Company::create([
            'name' => 'PT Debug Lokal',
            'code' => 'DBG01',
            'type' => 'holding',
            'shared_username' => 'holding.staff',
            'shared_password' => 'ProdShared#123',
        ]);

        $admin = User::create([
            'name' => 'Admin Produksi',
            'username' => 'admin',
            'password' => 'ProdAdmin#999',
            'is_active' => false,
            'must_change_password' => true,
        ]);

        $kasir = User::create([
            'name' => 'Kasir Produksi',
            'username' => 'kasir.prod',
            'password' => 'ProdKasir#999',
            'is_active' => true,
        ]);

        $rawSqlPath = $this->tempDir.DIRECTORY_SEPARATOR.'plain.sql';
        $this->artisan('db:snapshot', [
            '--output' => $rawSqlPath,
            '--include-transient' => true,
        ])->assertExitCode(0);

        // Prepend MariaDB 10.6+ sandbox comment to verify MySQL 8 import compatibility.
        $plainSql = "/*M!999999\\- enable the sandbox mode */\n".(file_get_contents($rawSqlPath) ?: '');
        $gzPath = $this->tempDir.DIRECTORY_SEPARATOR.'mariadb-style.sql.gz';
        file_put_contents($gzPath, gzencode($plainSql, 6));

        $this->artisan('db:import-snapshot', [
            'file' => $gzPath,
            '--database' => $this->tempImportDb,
            '--skip-migrate' => true,
            '--force' => true,
        ])->assertExitCode(0);

        DatabaseSnapshotHelper::withTargetDatabase($this->tempImportDb, function () use ($admin, $kasir, $company): void {
            $importedAdmin = DB::table('users')->where('id', $admin->id)->first();
            $this->assertNotNull($importedAdmin);
            $this->assertTrue(Hash::check('Demo@2026', $importedAdmin->password));
            $this->assertEquals(1, $importedAdmin->is_active);
            $this->assertEquals(0, $importedAdmin->must_change_password);

            $importedKasir = DB::table('users')->where('id', $kasir->id)->first();
            $this->assertNotNull($importedKasir);
            $this->assertTrue(Hash::check('ProdKasir#999', $importedKasir->password));

            $importedCompany = DB::table('companies')->where('id', $company->id)->first();
            $this->assertNotNull($importedCompany);
            $this->assertNull($importedCompany->shared_password_encrypted);
        });
    }

    public function test_db_import_snapshot_supports_reset_all_passwords_and_keep_passwords(): void
    {
        Company::create([
            'name' => 'PT Holding Uji',
            'code' => 'HOLD02',
            'type' => 'holding',
            'shared_username' => 'holding.staff',
            'shared_password' => 'ProdShared#123',
        ]);

        User::create([
            'name' => 'Admin Uji',
            'username' => 'admin',
            'password' => 'ProdAdmin#1',
            'is_active' => true,
        ]);

        User::create([
            'name' => 'Kasir Uji',
            'username' => 'kasir.uji',
            'password' => 'ProdKasir#1',
            'is_active' => true,
        ]);

        $snapPath = $this->tempDir.DIRECTORY_SEPARATOR.'users.sql.gz';
        $this->artisan('db:snapshot', ['--output' => $snapPath])->assertExitCode(0);

        $this->artisan('db:import-snapshot', [
            'file' => $snapPath,
            '--database' => $this->tempImportDb,
            '--reset-all-passwords' => true,
            '--password' => 'LocalDebug#2026',
            '--skip-migrate' => true,
            '--force' => true,
        ])->assertExitCode(0);

        DatabaseSnapshotHelper::withTargetDatabase($this->tempImportDb, function (): void {
            $kasir = DB::table('users')->where('username', 'kasir.uji')->first();
            $this->assertTrue(Hash::check('LocalDebug#2026', $kasir->password));

            $company = DB::table('companies')->where('code', 'HOLD02')->first();
            $this->assertTrue(Hash::check('LocalDebug#2026', $company->shared_password));
            $this->assertSame('LocalDebug#2026', Crypt::decryptString($company->shared_password_encrypted));
        });

        $this->artisan('db:import-snapshot', [
            'file' => $snapPath,
            '--database' => $this->tempImportDb,
            '--keep-passwords' => true,
            '--skip-migrate' => true,
            '--force' => true,
        ])->assertExitCode(0);

        DatabaseSnapshotHelper::withTargetDatabase($this->tempImportDb, function (): void {
            $admin = DB::table('users')->where('username', 'admin')->first();
            $kasir = DB::table('users')->where('username', 'kasir.uji')->first();
            $this->assertTrue(Hash::check('ProdAdmin#1', $admin->password));
            $this->assertTrue(Hash::check('ProdKasir#1', $kasir->password));
        });
    }

    public function test_import_snapshot_refuses_test_database_and_production_env(): void
    {
        $dummyFile = $this->tempDir.DIRECTORY_SEPARATOR.'dummy.sql';
        file_put_contents($dummyFile, '-- empty');

        $this->artisan('db:import-snapshot', [
            'file' => $dummyFile,
            '--force' => true,
        ])->assertExitCode(1);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->artisan('db:import-snapshot', [
                'file' => $dummyFile,
                '--database' => $this->tempImportDb,
                '--force' => true,
            ])->assertExitCode(1);

            $this->artisan('db:pull-prod', [
                '--host' => 'root@127.0.0.1',
                '--dry-run' => true,
            ])->assertExitCode(1);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_db_pull_prod_dry_run_and_remote_script_generation(): void
    {
        $this->artisan('db:pull-prod', [
            '--host' => 'root@10.0.0.1',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('root@10.0.0.1')
            ->expectsOutputToContain("auto-discover Coolify service 'pos_mysql'")
            ->assertExitCode(0);

        $command = new DbPullProdCommand;
        $script = $command->buildRemoteScript('pos_mysql', null, false);

        $this->assertStringContainsString('com.docker.compose.service', $script);
        $this->assertStringContainsString('--single-transaction --quick --no-tablespaces', $script);
        $this->assertStringContainsString('--ignore-table=${DB_NAME}.${tbl}', $script);
        $this->assertStringContainsString('gzip -c', $script);
    }
}
