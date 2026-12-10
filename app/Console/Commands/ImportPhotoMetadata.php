<?php

namespace App\Console\Commands;

use App\Domain\KnowledgeBase\Actions\ImportPhotoMetadataFromCsv;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('kb:photos-meta-import {plik : Ścieżka do pliku zdjecia.csv} {--by= : E-mail użytkownika z uprawnieniem do zarządzania bazą wiedzy} {--dry-run}')]
#[Description('Importuje metadane zdjęć gatunków z pliku CSV jako niezweryfikowane (bez pobierania plików)')]
class ImportPhotoMetadata extends Command
{
    public function handle(ImportPhotoMetadataFromCsv $import): int
    {
        $rawBy = $this->option('by');
        $email = is_string($rawBy) ? trim($rawBy) : '';
        if ($email === '') {
            $this->components->error('Podaj adres e-mail użytkownika z uprawnieniem do zarządzania bazą wiedzy w opcji --by.');

            return self::FAILURE;
        }

        $actor = User::query()->where('email', $email)->first();
        if ($actor === null) {
            $this->components->error("Nie znaleziono użytkownika o adresie e-mail: {$email}.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            $report = $import->handle($actor, $this->argument('plik'), $dryRun);
        } catch (AuthorizationException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Wynik', 'Liczba'],
            [
                ['utworzone', $report->created],
                ['bez zmian', $report->unchanged],
                ['pominięte', $report->skipped],
                ['ostrzeżenia', $report->warnings],
            ],
        );

        if ($report->skippedRows !== []) {
            $this->line('Pominięte wiersze:');
            foreach ($report->skippedRows as $item) {
                $this->line(" - {$item['file']}:{$item['row']}: {$item['reason']}");
            }
        }

        if ($report->warningItems !== []) {
            $this->line('Ostrzeżenia:');
            foreach ($report->warningItems as $item) {
                $this->line(" - {$item['file']}:{$item['row']}: {$item['message']}");
            }
        }

        if ($dryRun) {
            $this->components->warn('Tryb --dry-run: nie zapisano żadnych zmian w bazie.');
        }

        $this->components->info('Zdjęcia zapisano jako niezweryfikowane (verified=false). Przejrzyj je w panelu /admin, Baza wiedzy, Zdjęcia.');

        return self::SUCCESS;
    }
}
