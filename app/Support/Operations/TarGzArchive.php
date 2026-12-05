<?php

namespace App\Support\Operations;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Strumieniowy zapis i weryfikacja archiwum tar.gz (format USTAR z obsługą długich ścieżek GNU) bez zewnętrznych zależności.
 */
class TarGzArchive
{
    private const BLOCK_SIZE = 512;

    private const CHUNK_SIZE = 65536;

    /**
     * @param  array<string, string>  $directories  Mapa prefiks_w_archiwum => ścieżka_katalogu_na_dysku
     */
    public function create(string $targetPath, array $directories, ?string $excludePath = null, ?string $createdAtIso = null): int
    {
        $gz = gzopen($targetPath, 'wb9');
        if ($gz === false) {
            throw new RuntimeException("Nie można utworzyć pliku archiwum: {$targetPath}");
        }

        $excludeReal = $excludePath !== null && $excludePath !== '' ? realpath($excludePath) : false;
        $filesCount = 0;

        try {
            $meta = (string) json_encode([
                'created_at' => $createdAtIso ?? now()->utc()->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $this->writeStringEntry($gz, 'backup-meta.json', $meta, time());

            foreach ($directories as $prefix => $sourceDir) {
                if (! is_dir($sourceDir)) {
                    continue;
                }

                $sourceReal = realpath($sourceDir);
                if ($sourceReal === false) {
                    continue;
                }

                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($sourceReal, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                );

                /** @var SplFileInfo $file */
                foreach ($iterator as $file) {
                    if (! $file->isFile() || $file->isLink()) {
                        continue;
                    }

                    $fileReal = $file->getRealPath();
                    if ($fileReal === false) {
                        continue;
                    }

                    if ($excludeReal !== false && ($fileReal === $excludeReal || str_starts_with($fileReal, $excludeReal.DIRECTORY_SEPARATOR))) {
                        continue;
                    }

                    $relative = ltrim(str_replace('\\', '/', substr($fileReal, strlen($sourceReal))), '/');
                    if ($relative === '') {
                        continue;
                    }

                    $archiveName = trim($prefix, '/').'/'.$relative;
                    $this->writeFileEntry($gz, $archiveName, $fileReal);
                    $filesCount++;
                }
            }

            // Dwa zerowe bloki kończą archiwum tar.
            $this->gzWriteAll($gz, str_repeat("\0", self::BLOCK_SIZE * 2));
        } finally {
            gzclose($gz);
        }

        return $filesCount;
    }

    /**
     * Weryfikuje strukturę i sumy kontrolne nagłówków archiwum tar.gz oraz zwraca listę ścieżek plików.
     *
     * @return list<string>
     */
    public function listEntries(string $archivePath): array
    {
        if (! is_file($archivePath)) {
            throw new RuntimeException("Brak pliku archiwum: {$archivePath}");
        }

        $gz = gzopen($archivePath, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Nie można otworzyć archiwum: {$archivePath}");
        }

        $entries = [];
        $zeroBlock = str_repeat("\0", self::BLOCK_SIZE);
        $nextLongName = null;
        $sawEof = false;

        try {
            while (! gzeof($gz)) {
                $header = $this->gzReadExact($gz, self::BLOCK_SIZE);
                if ($header === '') {
                    break;
                }

                if (strlen($header) !== self::BLOCK_SIZE) {
                    throw new RuntimeException('Uszkodzone archiwum tar.gz (niepełny blok nagłówka).');
                }

                if ($header === $zeroBlock) {
                    $sawEof = true;
                    break;
                }

                $storedChecksum = (int) octdec(trim(substr($header, 148, 8)));
                $computedChecksum = $this->headerChecksum($header);
                if ($storedChecksum !== $computedChecksum) {
                    throw new RuntimeException('Uszkodzone archiwum tar.gz (nieprawidłowa suma kontrolna nagłówka).');
                }

                $size = (int) octdec(trim(substr($header, 124, 12)));
                $paddedSize = (int) (ceil($size / self::BLOCK_SIZE) * self::BLOCK_SIZE);
                $typeflag = $header[156];

                if ($typeflag === 'L') {
                    $longNameBlock = $this->gzReadExact($gz, $paddedSize);
                    if (strlen($longNameBlock) !== $paddedSize) {
                        throw new RuntimeException('Uszkodzone archiwum tar.gz (ucięta długa nazwa pliku).');
                    }
                    $nextLongName = rtrim(substr($longNameBlock, 0, $size), "\0");

                    continue;
                }

                $name = $nextLongName ?? rtrim(substr($header, 0, 100), "\0");
                $nextLongName = null;

                $this->gzSkipExact($gz, $paddedSize);

                if ($name !== '') {
                    $entries[] = $name;
                }
            }
        } finally {
            gzclose($gz);
        }

        if (! $sawEof || $entries === []) {
            throw new RuntimeException('Uszkodzone lub puste archiwum tar.gz.');
        }

        return $entries;
    }

    /** @param  resource  $gz */
    private function writeStringEntry($gz, string $name, string $content, int $mtime): void
    {
        $size = strlen($content);
        $this->writeHeaderWithLongName($gz, $name, $size, $mtime, '0');
        $this->gzWriteAll($gz, $content);
        $this->writePadding($gz, $size);
    }

    /** @param  resource  $gz */
    private function writeFileEntry($gz, string $name, string $filePath): void
    {
        $size = filesize($filePath);
        if ($size === false) {
            throw new RuntimeException("Nie można odczytać rozmiaru pliku: {$filePath}");
        }

        $mtime = filemtime($filePath);
        $this->writeHeaderWithLongName($gz, $name, $size, $mtime !== false ? $mtime : time(), '0');

        $stream = fopen($filePath, 'rb');
        if ($stream === false) {
            throw new RuntimeException("Nie można otworzyć pliku do archiwizacji: {$filePath}");
        }

        $written = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::CHUNK_SIZE);
                if ($chunk === false) {
                    throw new RuntimeException("Błąd odczytu pliku: {$filePath}");
                }
                if ($chunk === '') {
                    break;
                }
                $this->gzWriteAll($gz, $chunk);
                $written += strlen($chunk);
            }
        } finally {
            fclose($stream);
        }

        if ($written !== $size) {
            throw new RuntimeException("Zmienił się rozmiar pliku podczas archiwizacji: {$filePath}");
        }

        $this->writePadding($gz, $size);
    }

    /** @param  resource  $gz */
    private function writeHeaderWithLongName($gz, string $name, int $size, int $mtime, string $typeflag): void
    {
        if (strlen($name) > 100) {
            $longPayload = $name."\0";
            $this->gzWriteAll($gz, $this->buildHeader('././@LongLink', strlen($longPayload), $mtime, 'L'));
            $this->gzWriteAll($gz, $longPayload);
            $this->writePadding($gz, strlen($longPayload));
        }

        $this->gzWriteAll($gz, $this->buildHeader(substr($name, 0, 100), $size, $mtime, $typeflag));
    }

    private function buildHeader(string $name, int $size, int $mtime, string $typeflag): string
    {
        $header = pack(
            'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $name,
            sprintf('%07o', 0644)."\0",
            "0000000\0",
            "0000000\0",
            sprintf('%011o', $size)."\0",
            sprintf('%011o', $mtime)."\0",
            '        ',
            $typeflag,
            '',
            "ustar\0",
            '00',
            '',
            '',
            "0000000\0",
            "0000000\0",
            '',
            '',
        );

        $checksum = $this->headerChecksum($header);

        return substr($header, 0, 148).sprintf('%06o', $checksum)."\0 ".substr($header, 156);
    }

    private function headerChecksum(string $header): int
    {
        $normalized = substr($header, 0, 148).'        '.substr($header, 156);
        $sum = 0;
        for ($i = 0; $i < self::BLOCK_SIZE; $i++) {
            $sum += ord($normalized[$i]);
        }

        return $sum;
    }

    /** @param  resource  $gz */
    private function writePadding($gz, int $size): void
    {
        $remainder = $size % self::BLOCK_SIZE;
        if ($remainder > 0) {
            $this->gzWriteAll($gz, str_repeat("\0", self::BLOCK_SIZE - $remainder));
        }
    }

    /** @param  resource  $gz */
    private function gzWriteAll($gz, string $data): void
    {
        $length = strlen($data);
        if ($length === 0) {
            return;
        }

        $written = gzwrite($gz, $data, $length);
        if ($written === false || $written !== $length) {
            throw new RuntimeException('Błąd zapisu danych do archiwum tar.gz.');
        }
    }

    /** @param  resource  $gz */
    private function gzReadExact($gz, int $bytes): string
    {
        $buffer = '';
        while (strlen($buffer) < $bytes && ! gzeof($gz)) {
            $chunk = gzread($gz, $bytes - strlen($buffer));
            if ($chunk === false) {
                throw new RuntimeException('Błąd odczytu archiwum tar.gz.');
            }
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /** @param  resource  $gz */
    private function gzSkipExact($gz, int $bytes): void
    {
        $remaining = $bytes;
        while ($remaining > 0) {
            $toRead = min(self::CHUNK_SIZE, $remaining);
            $chunk = $this->gzReadExact($gz, $toRead);
            if (strlen($chunk) !== $toRead) {
                throw new RuntimeException('Uszkodzone archiwum tar.gz (ucięte dane pliku).');
            }
            $remaining -= $toRead;
        }
    }
}
