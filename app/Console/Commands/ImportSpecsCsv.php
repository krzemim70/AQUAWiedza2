<?php

namespace App\Console\Commands;

use App\Domain\KnowledgeBase\Actions\ImportSpecsFromCsv;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('kb:specs-import {katalog : Katalog z gatunki-zakresy.csv i produkty.csv} {--by= : E-mail użytkownika z uprawnieniem do redakcji specyfikacji} {--odczyt=2026-12-10} {--dry-run}')]
#[Description('Importuje zakresy gatunków i dane produktów z plików CSV jako szkice do weryfikacji')]
class ImportSpecsCsv extends Command
{
    public function handle(ImportSpecsFromCsv $import): int
    {
        $rawBy = $this->option('by');
        $email = is_string($rawBy) ? trim($rawBy) : '';
        if ($email === '') {
            $this->components->error('Podaj adres e-mail użytkownika z uprawnieniem do redakcji specyfikacji w opcji --by.');

            return self::FAILURE;
        }

        $actor = User::query()->where('email', $email)->first();
        if ($actor === null) {
            $this->components->error("Nie znaleziono użytkownika o adresie e-mail: {$email}.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            $report = $import->handle($actor, $this->argument('katalog'), $dryRun);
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

        if ($report->skippedColumns !== []) {
            $rows = [];
            foreach ($report->skippedColumns as $column => $count) {
                $rows[] = [$column, $count];
            }
            $this->table(['Pominięte kolumny', 'Liczba wartości'], $rows);
        }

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

        $this->components->info('Wpisy są w stanie Do weryfikacji. Zweryfikuj je w panelu /admin, Baza wiedzy, Redakcja specyfikacji.');

        return self::SUCCESS;
    }
}
