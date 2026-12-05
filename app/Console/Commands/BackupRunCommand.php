<?php

namespace App\Console\Commands;

use App\Support\Operations\BackupDatabase;
use App\Support\Operations\TarGzArchive;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

class BackupRunCommand extends Command
{
    private const SNAPSHOT_PATTERN = '/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4,})?$/';

    protected $signature = 'backup:run
        {--directory= : Katalog docelowy kopii zapasowych}
        {--retention-days= : Liczba dni przechowywania kopii}';

    protected $description = 'Tworzy kopię zapasową bazy danych i plików storage/app oraz usuwa przeterminowane kopie';

    public function __construct(
        private BackupDatabase $database,
        private TarGzArchive $archive,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $backupRoot = $this->resolveBackupDirectory();
        $retentionDays = $this->resolveRetentionDays();
        $connection = $this->database->resolveConnectionName();

        try {
            $settings = $this->database->connectionSettings($connection);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! in_array($settings['driver'], ['mysql', 'mariadb'], true)) {
            $this->error("Polecenie backup:run obsługuje połączenia MySQL/MariaDB (wykryto: {$settings['driver']}).");

            return self::FAILURE;
        }

        if ($settings['database'] === '') {
            $this->error('Brak skonfigurowanej nazwy bazy danych dla kopii zapasowej.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists($backupRoot);

        $createdAt = now()->utc();
        $snapshotName = $createdAt->format('Y-m-d_H-i-s');
        $snapshotDir = $backupRoot.DIRECTORY_SEPARATOR.$snapshotName;

        if (file_exists($snapshotDir)) {
            $snapshotName .= '-'.bin2hex(random_bytes(3));
            $snapshotDir = $backupRoot.DIRECTORY_SEPARATOR.$snapshotName;
        }

        File::ensureDirectoryExists($snapshotDir);

        $optionsFile = null;
        $tempSqlPath = $snapshotDir.DIRECTORY_SEPARATOR.'database.sql';
        $sqlGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'database.sql.gz';
        $storageGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'storage.tar.gz';

        try {
            $optionsFile = $this->database->writeOptionsFile($settings);

            $binary = config('operations.backup.mysqldump_binary', 'mysqldump');
            $mysqldump = is_string($binary) && trim($binary) !== '' ? trim($binary) : 'mysqldump';
            $timeout = max(30, (int) config('operations.backup.timeout_seconds', 600));

            $result = Process::timeout($timeout)->run([
                $mysqldump,
                '--defaults-extra-file='.$optionsFile,
                '--single-transaction',
                '--quick',
                '--no-tablespaces',
                '--triggers',
                '--default-character-set=utf8mb4',
                '--result-file='.$tempSqlPath,
                $settings['database'],
            ]);

            if (! $result->successful()) {
                throw new RuntimeException('Polecenie mysqldump zakończyło się błędem: '.trim($result->errorOutput() ?: $result->output()));
            }

            $sqlSize = is_file($tempSqlPath) ? filesize($tempSqlPath) : false;
            if ($sqlSize === false || $sqlSize === 0) {
                throw new RuntimeException('Polecenie mysqldump nie utworzyło niepustego pliku zrzutu.');
            }

            $this->gzipFile($tempSqlPath, $sqlGzPath);

            $storageFilesCount = $this->archive->create(
                $storageGzPath,
                [
                    'public' => storage_path('app/public'),
                    'private' => storage_path('app/private'),
                ],
                $backupRoot,
                $createdAt->toIso8601String(),
            );

            $requiredTables = $this->requiredTables();
            $inspection = $this->database->inspectTables($connection, $requiredTables);

            $dbHash = hash_file('sha256', $sqlGzPath);
            $storageHash = hash_file('sha256', $storageGzPath);
            $dbBytes = filesize($sqlGzPath);
            $storageBytes = filesize($storageGzPath);

            if ($dbHash === false || $storageHash === false || $dbBytes === false || $storageBytes === false) {
                throw new RuntimeException('Nie można obliczyć sum kontrolnych lub rozmiarów plików kopii.');
            }

            $manifest = [
                'created_at' => $createdAt->toIso8601String(),
                'connection' => $connection,
                'database' => $settings['database'],
                'database_file' => 'database.sql.gz',
                'database_sha256' => $dbHash,
                'database_bytes' => $dbBytes,
                'storage_file' => 'storage.tar.gz',
                'storage_sha256' => $storageHash,
                'storage_bytes' => $storageBytes,
                'storage_files_count' => $storageFilesCount,
                'table_count' => $inspection['table_count'],
                'key_table_rows' => $inspection['key_table_rows'],
            ];

            $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false || file_put_contents($snapshotDir.DIRECTORY_SEPARATOR.'manifest.json', $encoded."\n") === false) {
                throw new RuntimeException('Nie można zapisać pliku manifest.json kopii zapasowej.');
            }
        } catch (Throwable $e) {
            File::deleteDirectory($snapshotDir);
            $this->error('Tworzenie kopii zapasowej nie powiodło się: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if (is_file($tempSqlPath)) {
                @unlink($tempSqlPath);
            }
            if ($optionsFile !== null && is_file($optionsFile)) {
                @unlink($optionsFile);
            }
        }

        $pruned = $this->pruneOldBackups($backupRoot, $retentionDays, $snapshotName);

        $this->info("Zapisano kopię zapasową: {$snapshotName} (plików storage: {$storageFilesCount}, usuniętych starych kopii: {$pruned}).");

        return self::SUCCESS;
    }

    private function resolveBackupDirectory(): string
    {
        $option = $this->option('directory');
        if (is_string($option) && trim($option) !== '') {
            return rtrim(trim($option), '/\\');
        }

        $configured = config('operations.backup.directory');

        return is_string($configured) && trim($configured) !== ''
            ? rtrim(trim($configured), '/\\')
            : storage_path('backups');
    }

    private function resolveRetentionDays(): int
    {
        $option = $this->option('retention-days');
        if (is_string($option) && is_numeric($option)) {
            return max(1, (int) $option);
        }

        return max(1, (int) config('operations.backup.retention_days', 14));
    }

    /** @return list<string> */
    private function requiredTables(): array
    {
        $configured = config('operations.backup.verify.required_tables', []);
        if (! is_array($configured)) {
            return [];
        }

        $tables = [];
        foreach ($configured as $item) {
            if (is_string($item) && $item !== '') {
                $tables[] = $item;
            }
        }

        return $tables;
    }

    private function gzipFile(string $sourcePath, string $targetPath): void
    {
        $in = fopen($sourcePath, 'rb');
        if ($in === false) {
            throw new RuntimeException("Nie można otworzyć pliku zrzutu SQL: {$sourcePath}");
        }

        $out = gzopen($targetPath, 'wb9');
        if ($out === false) {
            fclose($in);

            throw new RuntimeException("Nie można utworzyć skompresowanego pliku zrzutu: {$targetPath}");
        }

        try {
            while (! feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Błąd odczytu pliku zrzutu SQL podczas kompresji.');
                }
                if ($chunk === '') {
                    break;
                }
                if (gzwrite($out, $chunk, strlen($chunk)) === false) {
                    throw new RuntimeException('Błąd zapisu skompresowanego pliku zrzutu SQL.');
                }
            }
        } finally {
            fclose($in);
            gzclose($out);
        }
    }

    private function pruneOldBackups(string $backupRoot, int $retentionDays, string $keepSnapshotName): int
    {
        $entries = scandir($backupRoot);
        if ($entries === false) {
            return 0;
        }

        $cutoff = now()->utc()->subDays($retentionDays);
        $removed = 0;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === $keepSnapshotName) {
                continue;
            }

            if (preg_match(self::SNAPSHOT_PATTERN, $entry) !== 1) {
                continue;
            }

            $fullPath = $backupRoot.DIRECTORY_SEPARATOR.$entry;
            if (! is_dir($fullPath)) {
                continue;
            }

            $created = $this->snapshotCreatedAt($fullPath, $entry);
            if ($created !== null && $created->lt($cutoff)) {
                if (File::deleteDirectory($fullPath)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    private function snapshotCreatedAt(string $snapshotDir, string $name): ?CarbonImmutable
    {
        $manifestPath = $snapshotDir.DIRECTORY_SEPARATOR.'manifest.json';
        if (is_file($manifestPath)) {
            $raw = file_get_contents($manifestPath);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && is_string($decoded['created_at'] ?? null)) {
                    try {
                        return CarbonImmutable::parse($decoded['created_at'])->utc();
                    } catch (Throwable) {
                        // Przejście do odczytu daty z nazwy katalogu.
                    }
                }
            }
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d_H-i-s', substr($name, 0, 19), 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
