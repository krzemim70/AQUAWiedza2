<?php

namespace App\Support\Operations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Pomocnik połączeń bazodanowych dla kopii zapasowych: bezpieczny plik opcji MySQL, przygotowanie bazy próbnej i kontrola tabel.
 */
class BackupDatabase
{
    public const TRIAL_CONNECTION = 'backup_verify';

    public function resolveConnectionName(?string $override = null): string
    {
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        $configured = config('operations.backup.connection');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $default = config('database.default');

        return is_string($default) && trim($default) !== '' ? trim($default) : 'mysql';
    }

    /**
     * @return array{driver: string, host: string, port: string, database: string, username: string, password: string, unix_socket: string}
     */
    public function connectionSettings(string $connection): array
    {
        $raw = config("database.connections.{$connection}");
        if (! is_array($raw)) {
            throw new RuntimeException("Nie znaleziono konfiguracji połączenia bazy danych: {$connection}.");
        }

        $hostValue = $raw['host'] ?? '127.0.0.1';
        if (is_array($hostValue)) {
            $hostValue = $hostValue[0] ?? '127.0.0.1';
        }

        return [
            'driver' => is_string($raw['driver'] ?? null) ? $raw['driver'] : '',
            'host' => is_scalar($hostValue) ? (string) $hostValue : '127.0.0.1',
            'port' => is_scalar($raw['port'] ?? null) ? (string) $raw['port'] : '3306',
            'database' => is_string($raw['database'] ?? null) ? $raw['database'] : '',
            'username' => is_string($raw['username'] ?? null) ? $raw['username'] : '',
            'password' => is_string($raw['password'] ?? null) ? $raw['password'] : '',
            'unix_socket' => is_string($raw['unix_socket'] ?? null) ? $raw['unix_socket'] : '',
        ];
    }

    /**
     * Tworzy tymczasowy plik opcji MySQL (`--defaults-extra-file`) z ograniczonymi uprawnieniami,
     * dzięki czemu poświadczenia nie pojawiają się w argumentach procesu.
     *
     * @param  array{host: string, port: string, username: string, password: string, unix_socket: string}  $settings
     */
    public function writeOptionsFile(array $settings): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aikwarium-mysql-'.bin2hex(random_bytes(16)).'.cnf';
        $lines = [
            '[client]',
            'host='.$this->quoteOption($settings['host']),
            'port='.$this->quoteOption($settings['port']),
            'user='.$this->quoteOption($settings['username']),
            'password='.$this->quoteOption($settings['password']),
        ];

        if ($settings['unix_socket'] !== '') {
            $lines[] = 'socket='.$this->quoteOption($settings['unix_socket']);
        }

        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Nie można utworzyć tymczasowego pliku opcji MySQL.');
        }

        try {
            $payload = implode("\n", $lines)."\n";
            if (fwrite($handle, $payload) !== strlen($payload)) {
                throw new RuntimeException('Nie można zapisać tymczasowego pliku opcji MySQL.');
            }
        } finally {
            fclose($handle);
        }

        @chmod($path, 0600);

        return $path;
    }

    /**
     * @param  list<string>  $requiredTables
     * @return array{table_count: int, key_table_rows: array<string, int>, missing_tables: list<string>}
     */
    public function inspectTables(?string $connection, array $requiredTables): array
    {
        $tables = Schema::connection($connection)->getTableListing(schemaQualified: false);
        $tableMap = array_flip($tables);

        $keyTableRows = [];
        $missingTables = [];

        foreach ($requiredTables as $table) {
            if (! isset($tableMap[$table])) {
                $missingTables[] = $table;

                continue;
            }

            $keyTableRows[$table] = (int) DB::connection($connection)->table($table)->count();
        }

        return [
            'table_count' => count($tables),
            'key_table_rows' => $keyTableRows,
            'missing_tables' => $missingTables,
        ];
    }

    public function prepareTrialDatabase(string $sourceConnection, string $verifyDatabase): string
    {
        $baseConfig = config("database.connections.{$sourceConnection}");
        if (! is_array($baseConfig)) {
            throw new RuntimeException("Nie znaleziono konfiguracji połączenia źródłowego: {$sourceConnection}.");
        }

        $trialConfig = $baseConfig;
        $trialConfig['database'] = $verifyDatabase;

        config(['database.connections.'.self::TRIAL_CONNECTION => $trialConfig]);
        DB::purge(self::TRIAL_CONNECTION);

        Schema::connection(self::TRIAL_CONNECTION)->dropAllViews();
        Schema::connection(self::TRIAL_CONNECTION)->dropAllTables();

        return self::TRIAL_CONNECTION;
    }

    public function purgeTrialConnection(string $trialConnection = self::TRIAL_CONNECTION): void
    {
        DB::purge($trialConnection);
    }

    private function quoteOption(string $value): string
    {
        $escaped = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $value);

        return '"'.$escaped.'"';
    }
}
