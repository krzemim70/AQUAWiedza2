<?php

use App\Support\Operations\BackupDatabase;
use App\Support\Operations\TarGzArchive;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->backupDir = storage_path('framework/testing/backups-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->backupDir);
    $this->createdStorageFiles = [];
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->backupDir);
    foreach ($this->createdStorageFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
});

it('creates database and storage backup using options file and enforces retention', function () {
    Carbon::setTestNow('2026-12-05 02:30:00');

    $publicMarker = '_backup_pub_'.bin2hex(random_bytes(4)).'.txt';
    $privateMarker = '_backup_priv_'.bin2hex(random_bytes(4)).'.txt';
    File::ensureDirectoryExists(storage_path('app/public'));
    File::ensureDirectoryExists(storage_path('app/private'));
    $publicPath = storage_path('app/public/'.$publicMarker);
    $privatePath = storage_path('app/private/'.$privateMarker);
    file_put_contents($publicPath, 'public-content');
    file_put_contents($privatePath, 'private-content');
    $this->createdStorageFiles[] = $publicPath;
    $this->createdStorageFiles[] = $privatePath;

    // Przygotowanie starej, świeżej oraz niezwiązanej zawartości katalogu kopii.
    $oldSnapshot = $this->backupDir.DIRECTORY_SEPARATOR.'2026-11-10_02-30-00';
    $recentSnapshot = $this->backupDir.DIRECTORY_SEPARATOR.'2026-12-01_02-30-00';
    $unrelatedDir = $this->backupDir.DIRECTORY_SEPARATOR.'notatki';
    File::ensureDirectoryExists($oldSnapshot);
    File::ensureDirectoryExists($recentSnapshot);
    File::ensureDirectoryExists($unrelatedDir);

    $capturedCommand = [];
    $capturedOptionsFile = '';
    $capturedOptionsContent = '';

    Process::fake(function (PendingProcess $process) use (&$capturedCommand, &$capturedOptionsFile, &$capturedOptionsContent) {
        $capturedCommand = is_array($process->command) ? $process->command : [$process->command];
        foreach ($capturedCommand as $arg) {
            if (is_string($arg) && str_starts_with($arg, '--defaults-extra-file=')) {
                $capturedOptionsFile = substr($arg, strlen('--defaults-extra-file='));
                if (is_file($capturedOptionsFile)) {
                    $capturedOptionsContent = (string) file_get_contents($capturedOptionsFile);
                }
            }
            if (is_string($arg) && str_starts_with($arg, '--result-file=')) {
                $resultFile = substr($arg, strlen('--result-file='));
                file_put_contents($resultFile, "-- zrzut testowy\nSELECT 1;\n");
            }
        }

        return Process::result();
    });

    config([
        'operations.backup.directory' => $this->backupDir,
        'operations.backup.retention_days' => 14,
    ]);

    $this->artisan('backup:run')->assertSuccessful();

    // Poświadczenia przekazywane przez plik opcji, nigdy w argumentach procesu; plik usuwany po zakończeniu.
    expect($capturedCommand[1] ?? '')->toStartWith('--defaults-extra-file=')
        ->and(implode(' ', $capturedCommand))->not->toContain('--password')
        ->and($capturedOptionsContent)->toContain('[client]')
        ->and($capturedOptionsContent)->toContain('user=')
        ->and($capturedOptionsContent)->toContain('password=')
        ->and(is_file($capturedOptionsFile))->toBeFalse();

    $snapshotDir = $this->backupDir.DIRECTORY_SEPARATOR.'2026-12-05_02-30-00';
    $sqlGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'database.sql.gz';
    $storageGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'storage.tar.gz';
    $manifestPath = $snapshotDir.DIRECTORY_SEPARATOR.'manifest.json';

    expect(is_file($sqlGzPath))->toBeTrue()
        ->and(is_file($storageGzPath))->toBeTrue()
        ->and(is_file($manifestPath))->toBeTrue();

    expect(gzdecode((string) file_get_contents($sqlGzPath)))->toBe("-- zrzut testowy\nSELECT 1;\n");

    $entries = app(TarGzArchive::class)->listEntries($storageGzPath);
    expect($entries)->toContain('backup-meta.json')
        ->toContain('public/'.$publicMarker)
        ->toContain('private/'.$privateMarker);

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    expect($manifest)->toBeArray()
        ->and($manifest['database_sha256'])->toBe(hash_file('sha256', $sqlGzPath))
        ->and($manifest['storage_sha256'])->toBe(hash_file('sha256', $storageGzPath))
        ->and($manifest['table_count'])->toBeGreaterThan(0)
        ->and($manifest['key_table_rows']['migrations'])->toBeGreaterThan(0);

    // Retencja usuwa kopię sprzed 25 dni, zachowuje kopię sprzed 4 dni i nie rusza obcych katalogów.
    expect(is_dir($oldSnapshot))->toBeFalse()
        ->and(is_dir($recentSnapshot))->toBeTrue()
        ->and(is_dir($unrelatedDir))->toBeTrue();
});

it('removes partial backup directory when mysqldump fails', function () {
    Carbon::setTestNow('2026-12-05 02:30:00');
    config(['operations.backup.directory' => $this->backupDir]);

    Process::fake(fn () => Process::result(errorOutput: 'Access denied', exitCode: 2));

    $this->artisan('backup:run')->assertFailed();

    expect(is_dir($this->backupDir.DIRECTORY_SEPARATOR.'2026-12-05_02-30-00'))->toBeFalse();
});

it('inspects live test database tables directly via BackupDatabase', function () {
    $inspection = app(BackupDatabase::class)->inspectTables(null, [
        'migrations',
        'users',
        'setting_versions',
        'catalog_records',
        'shops',
    ]);

    expect($inspection['table_count'])->toBeGreaterThan(0)
        ->and($inspection['missing_tables'])->toBe([])
        ->and($inspection['key_table_rows']['migrations'])->toBeGreaterThan(0);
});

it('refuses backup:verify when trial database is missing or matches primary database', function () {
    Process::fake();
    config(['operations.backup.directory' => $this->backupDir]);

    config(['operations.backup.verify.database' => null]);
    $this->artisan('backup:verify')->assertFailed();

    $primaryDb = (string) config('database.connections.'.config('database.default').'.database');
    config(['operations.backup.verify.database' => $primaryDb]);
    $this->artisan('backup:verify')->assertFailed();

    Process::assertNothingRan();
});

it('verifies latest backup restore, checksums, storage archive and table row counts', function () {
    $snapshotDir = $this->backupDir.DIRECTORY_SEPARATOR.'2026-12-05_02-30-00';
    File::ensureDirectoryExists($snapshotDir);

    $sqlGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'database.sql.gz';
    $storageGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'storage.tar.gz';

    file_put_contents($sqlGzPath, gzencode("CREATE TABLE test_t (id INT);\n"));
    app(TarGzArchive::class)->create($storageGzPath, [], null, '2026-12-05T02:30:00+00:00');

    file_put_contents($snapshotDir.DIRECTORY_SEPARATOR.'manifest.json', (string) json_encode([
        'created_at' => '2026-12-05T02:30:00+00:00',
        'database_sha256' => hash_file('sha256', $sqlGzPath),
        'storage_sha256' => hash_file('sha256', $storageGzPath),
        'table_count' => 12,
        'key_table_rows' => [
            'migrations' => 5,
            'users' => 2,
        ],
    ]));

    $stubDb = new class extends BackupDatabase
    {
        public bool $prepared = false;

        public bool $purged = false;

        public function prepareTrialDatabase(string $sourceConnection, string $verifyDatabase): string
        {
            $this->prepared = true;

            return self::TRIAL_CONNECTION;
        }

        public function purgeTrialConnection(string $trialConnection = self::TRIAL_CONNECTION): void
        {
            $this->purged = true;
        }

        public function inspectTables(?string $connection, array $requiredTables): array
        {
            return [
                'table_count' => 12,
                'key_table_rows' => [
                    'migrations' => 5,
                    'users' => 2,
                    'setting_versions' => 0,
                    'catalog_records' => 0,
                    'shops' => 0,
                ],
                'missing_tables' => [],
            ];
        }
    };

    app()->instance(BackupDatabase::class, $stubDb);

    $capturedCommand = [];
    $capturedOptionsFile = '';
    $capturedSqlInput = '';

    Process::fake(function (PendingProcess $process) use (&$capturedCommand, &$capturedOptionsFile, &$capturedSqlInput) {
        $capturedCommand = is_array($process->command) ? $process->command : [$process->command];
        foreach ($capturedCommand as $arg) {
            if (is_string($arg) && str_starts_with($arg, '--defaults-extra-file=')) {
                $capturedOptionsFile = substr($arg, strlen('--defaults-extra-file='));
            }
        }
        if (is_resource($process->input)) {
            $capturedSqlInput = (string) stream_get_contents($process->input);
        }

        return Process::result();
    });

    config([
        'operations.backup.directory' => $this->backupDir,
        'operations.backup.verify.database' => 'aikwarium_verify_probe',
    ]);

    $this->artisan('backup:verify')->assertSuccessful();

    expect($stubDb->prepared)->toBeTrue()
        ->and($stubDb->purged)->toBeTrue()
        ->and($capturedCommand[1] ?? '')->toStartWith('--defaults-extra-file=')
        ->and(implode(' ', $capturedCommand))->not->toContain('--password')
        ->and($capturedSqlInput)->toContain('CREATE TABLE test_t')
        ->and(is_file($capturedOptionsFile))->toBeFalse();
});

it('fails backup:verify on checksum mismatch or mismatched restored row counts', function () {
    $snapshotDir = $this->backupDir.DIRECTORY_SEPARATOR.'2026-12-05_02-30-00';
    File::ensureDirectoryExists($snapshotDir);

    $sqlGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'database.sql.gz';
    $storageGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'storage.tar.gz';

    file_put_contents($sqlGzPath, gzencode("SELECT 1;\n"));
    app(TarGzArchive::class)->create($storageGzPath, [], null, '2026-12-05T02:30:00+00:00');

    // Najpierw błędna suma kontrolna — weryfikacja musi przerwać przed uruchomieniem mysql.
    file_put_contents($snapshotDir.DIRECTORY_SEPARATOR.'manifest.json', (string) json_encode([
        'created_at' => '2026-12-05T02:30:00+00:00',
        'database_sha256' => str_repeat('0', 64),
        'storage_sha256' => hash_file('sha256', $storageGzPath),
        'table_count' => 12,
        'key_table_rows' => ['migrations' => 5, 'users' => 2],
    ]));

    Process::fake();
    config([
        'operations.backup.directory' => $this->backupDir,
        'operations.backup.verify.database' => 'aikwarium_verify_probe',
    ]);

    $this->artisan('backup:verify')->assertFailed();
    Process::assertNothingRan();

    // Poprawiamy sumy kontrolne, ale baza próbna ma inną liczbę wierszy w tabeli users.
    file_put_contents($snapshotDir.DIRECTORY_SEPARATOR.'manifest.json', (string) json_encode([
        'created_at' => '2026-12-05T02:30:00+00:00',
        'database_sha256' => hash_file('sha256', $sqlGzPath),
        'storage_sha256' => hash_file('sha256', $storageGzPath),
        'table_count' => 12,
        'key_table_rows' => ['migrations' => 5, 'users' => 2],
    ]));

    app()->instance(BackupDatabase::class, new class extends BackupDatabase
    {
        public function prepareTrialDatabase(string $sourceConnection, string $verifyDatabase): string
        {
            return self::TRIAL_CONNECTION;
        }

        public function purgeTrialConnection(string $trialConnection = self::TRIAL_CONNECTION): void {}

        public function inspectTables(?string $connection, array $requiredTables): array
        {
            return [
                'table_count' => 12,
                'key_table_rows' => ['migrations' => 5, 'users' => 1],
                'missing_tables' => [],
            ];
        }
    });

    Process::fake(fn () => Process::result());

    $this->artisan('backup:verify')->assertFailed();
});
