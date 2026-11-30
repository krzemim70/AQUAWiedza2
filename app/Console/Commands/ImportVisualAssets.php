<?php

namespace App\Console\Commands;

use App\Domain\KnowledgeBase\Actions\ImportVisualAssets as ImportAssets;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use JsonException;

#[Signature('kb:assets-import {manifest : Ścieżka do manifestu JSON}')]
#[Description('Rejestruje zatwierdzone lokalne zasoby kreatora i ich pochodzenie')]
class ImportVisualAssets extends Command
{
    public function handle(ImportAssets $import): int
    {
        try {
            $count = $import->handle((string) $this->argument('manifest'));
        } catch (ValidationException $e) {
            $this->components->error(collect($e->errors())->flatten()->implode(' '));

            return self::FAILURE;
        } catch (DomainException|JsonException $e) {
            $this->components->error('Błąd manifestu: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->components->info("Zarejestrowano zasoby: $count.");

        return self::SUCCESS;
    }
}
