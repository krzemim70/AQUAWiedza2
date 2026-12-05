<?php

namespace App\Console\Commands;

use App\Support\Operations\BackupDatabase;
use App\Support\Operations\TarGzArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

class BackupVerifyCommand extends Command
{
    private const SNAPSHOT_PATTERN = '/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4,})?$/';

    protected $signature = 'backup:verify
        {--directory= : Katalog z kopiami zapasowymi}
        {--backup= : Nazwa konkretnej kopii do weryfikacji (domyślnie najnowsza)}';

    protected $description = 'Odtwarza najnowszą kopię bazy do bazy próbnej i sprawdza integralność tabel oraz archiwum plików';

    public function __construct(
        private BackupDatabase $database,
        private TarGzArchive $archive,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $verifyDatabase = config('operations.backup.verify.database');
        if (! is_string($verifyDatabase) || trim($verifyDatabase) === '') {
            $this->error('Brak skonfigurowanej bazy próbnej (BACKUP_VERIFY_DATABASE).');

            return self::FAILURE;
        }
        $verifyDatabase = trim($verifyDatabase);

        $sourceConnection = $this->database->resolveConnectionName();

        try {
            $settings = $this->database->connectionSettings($sourceConnection);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! in_array($settings['driver'], ['mysql', 'mariadb'], true)) {
            $this->error("Polecenie backup:verify obsługuje połączenia MySQL/MariaDB (wykryto: {$settings['driver']}).");

            return self::FAILURE;
        }

        if (strtolower($verifyDatabase) === strtolower($settings['database'])) {
            $this->error('Baza próbna do weryfikacji nie może być taka sama jak baza główna.');

            return self::FAILURE;
        }

        $backupRoot = $this->resolveBackupDirectory();
        $snapshotDir = $this->resolveSnapshotDirectory($backupRoot);
        if ($snapshotDir === null) {
            $this->error("Nie znaleziono kopii zapasowej w katalogu: {$backupRoot}.");

            return self::FAILURE;
        }

        $sqlGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'database.sql.gz';
        $storageGzPath = $snapshotDir.DIRECTORY_SEPARATOR.'storage.tar.gz';

        if (! is_file($sqlGzPath) || ! is_file($storageGzPath)) {
            $this->error('Wybrana kopia jest niekompletna (brak pliku database.sql.gz lub storage.tar.gz).');

            return self::FAILURE;
        }

        try {
            $manifest = $this->readManifest($snapshotDir.DIRECTORY_SEPARATOR.'manifest.json');
        } catch (Throwable) {
            $this->error('Plik manifest.json kopii zapasowej jest uszkodzony.');

            return self::FAILURE;
        }

        if ($manifest !== null) {
            if (! $this->verifyChecksum($sqlGzPath, $manifest['database_sha256'] ?? null, 'database.sql.gz')) {
                return self::FAILURE;
            }
            if (! $this->verifyChecksum($storageGzPath, $manifest['storage_sha256'] ?? null, 'storage.tar.gz')) {
                return self::FAILURE;
            }
        }

        try {
            $archiveEntries = $this->archive->listEntries($storageGzPath);
        } catch (Throwable $e) {
            $this->error('Weryfikacja archiwum storage.tar.gz nie powiodła się: '.$e->getMessage());

            return self::FAILURE;
        }

        $tempSqlPath = null;
        $optionsFile = null;
        $trialConnection = null;

        try {
            $tempSqlPath = $this->gunzipToTempFile($sqlGzPath);
            $trialConnection = $this->database->prepareTrialDatabase($sourceConnection, $verifyDatabase);
            $optionsFile = $this->database->writeOptionsFile($settings);

            $binary = config('operations.backup.mysql_binary', 'mysql');
            $mysql = is_string($binary) && trim($binary) !== '' ? trim($binary) : 'mysql';
            $timeout = max(30, (int) config('operations.backup.timeout_seconds', 600));

            $stream = fopen($tempSqlPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Nie można otworzyć rozpakowanego pliku zrzutu SQL.');
            }

            try {
                $result = Process::timeout($timeout)->input($stream)->run([
                    $mysql,
                    '--defaults-extra-file='.$optionsFile,
                    '--default-character-set=utf8mb4',
                    $verifyDatabase,
                ]);
            } finally {
                fclose($stream);
            }

            if (! $result->successful()) {
                throw new RuntimeException('Odtworzenie bazy przez mysql zakończyło się błędem: '.trim($result->errorOutput() ?: $result->output()));
            }

            $requiredTables = $this->requiredTables($manifest);
            $inspection = $this->database->inspectTables($trialConnection, $requiredTables);
        } catch (Throwable $e) {
            $this->error('Weryfikacja kopii zapasowej nie powiodła się: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if ($tempSqlPath !== null && is_file($tempSqlPath)) {
                @unlink($tempSqlPath);
            }
            if ($optionsFile !== null && is_file($optionsFile)) {
                @unlink($optionsFile);
            }
            if ($trialConnection !== null) {
                $this->database->purgeTrialConnection($trialConnection);
            }
        }

        if ($inspection['table_count'] === 0) {
            $this->error('Po odtworzeniu baza próbna nie zawiera żadnych tabel.');

            return self::FAILURE;
        }

        if ($inspection['missing_tables'] !== []) {
            $this->error('Brak kluczowych tabel po odtworzeniu: '.implode(', ', $inspection['missing_tables']).'.');

            return self::FAILURE;
        }

        if ($manifest !== null && is_int($manifest['table_count'] ?? null) && $inspection['table_count'] < $manifest['table_count']) {
            $expected = $manifest['table_count'];
            $actual = $inspection['table_count'];
            $this->error("Nieprawidłowa liczba tabel po odtworzeniu: oczekiwano co najmniej {$expected}, otrzymano {$actual}.");

            return self::FAILURE;
        }

        if ($manifest !== null && is_array($manifest['key_table_rows'] ?? null)) {
            foreach ($manifest['key_table_rows'] as $table => $expectedRows) {
                if (! is_string($table) || ! is_int($expectedRows)) {
                    continue;
                }

                $actualRows = $inspection['key_table_rows'][$table] ?? null;
                if ($actualRows !== $expectedRows) {
                    $actualText = $actualRows === null ? 'brak tabeli' : (string) $actualRows;
                    $this->error("Niezgodna liczba wierszy w tabeli {$table}: oczekiwano {$expectedRows}, otrzymano {$actualText}.");

                    return self::FAILURE;
                }
            }
        } elseif (($inspection['key_table_rows']['migrations'] ?? 0) < 1) {
            $this->error('Tabela migrations w bazie próbnej jest pusta.');

            return self::FAILURE;
        }

        $snapshotName = basename($snapshotDir);
        $archiveCount = count($archiveEntries);
        $this->info("Zweryfikowano kopię {$snapshotName}: tabel {$inspection['table_count']}, wpisów w archiwum plików {$archiveCount}.");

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

    private function resolveSnapshotDirectory(string $backupRoot): ?string
    {
        if (! is_dir($backupRoot)) {
            return null;
        }

        $requested = $this->option('backup');
        if (is_string($requested) && trim($requested) !== '') {
            $name = trim($requested);
            if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1 || $name === '.' || $name === '..') {
                return null;
            }

            $candidate = $backupRoot.DIRECTORY_SEPARATOR.$name;

            return is_dir($candidate) ? $candidate : null;
        }

        $entries = scandir($backupRoot);
        if ($entries === false) {
            return null;
        }

        $snapshots = [];
        foreach ($entries as $entry) {
            if (preg_match(self::SNAPSHOT_PATTERN, $entry) === 1 && is_dir($backupRoot.DIRECTORY_SEPARATOR.$entry)) {
                $snapshots[] = $entry;
            }
        }

        if ($snapshots === []) {
            return null;
        }

        rsort($snapshots, SORT_STRING);

        return $backupRoot.DIRECTORY_SEPARATOR.$snapshots[0];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifest(string $manifestPath): ?array
    {
        if (! is_file($manifestPath)) {
            return null;
        }

        $raw = file_get_contents($manifestPath);
        if ($raw === false) {
            throw new RuntimeException('Nie można odczytać pliku manifest.json.');
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Nieprawidłowa zawartość pliku manifest.json.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function verifyChecksum(string $path, mixed $expected, string $label): bool
    {
        if (! is_string($expected) || $expected === '') {
            return true;
        }

        $actual = hash_file('sha256', $path);
        if ($actual === false || ! hash_equals($expected, $actual)) {
            $this->error("Niezgodna suma kontrolna SHA-256 pliku {$label}.");

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $manifest
     * @return list<string>
     */
    private function requiredTables(?array $manifest): array
    {
        /** @var array<string, true> $tables */
        $tables = [];
        $configured = config('operations.backup.verify.required_tables', []);
        if (is_array($configured)) {
            foreach ($configured as $item) {
                if (is_string($item) && $item !== '') {
                    $tables[$item] = true;
                }
            }
        }

        if ($manifest !== null && is_array($manifest['key_table_rows'] ?? null)) {
            foreach (array_keys($manifest['key_table_rows']) as $table) {
                if (is_string($table) && $table !== '') {
                    $tables[$table] = true;
                }
            }
        }

        return array_keys($tables);
    }

    private function gunzipToTempFile(string $gzPath): string
    {
        $tempPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aikwarium-restore-'.bin2hex(random_bytes(16)).'.sql';
        $in = gzopen($gzPath, 'rb');
        if ($in === false) {
            throw new RuntimeException("Nie można otworzyć pliku kopii bazy: {$gzPath}");
        }

        $out = fopen($tempPath, 'xb');
        if ($out === false) {
            gzclose($in);

            throw new RuntimeException('Nie można utworzyć tymczasowego pliku SQL do odtworzenia.');
        }

        try {
            while (! gzeof($in)) {
                $chunk = gzread($in, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Błąd dekompresji pliku kopii bazy.');
                }
                if ($chunk === '') {
                    break;
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Błąd zapisu tymczasowego pliku SQL do odtworzenia.');
                }
            }
        } catch (Throwable $e) {
            fclose($out);
            gzclose($in);
            @unlink($tempPath);

            throw $e;
        }

        fclose($out);
        gzclose($in);

        $tempSize = filesize($tempPath);
        if ($tempSize === false || $tempSize === 0) {
            @unlink($tempPath);

            throw new RuntimeException('Rozpakowany zrzut bazy danych jest pusty.');
        }

        return $tempPath;
    }
}
