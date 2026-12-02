<?php

namespace App\Domain\Advisor;

use App\Domain\Advisor\Actions\ExportCreatorBundle;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Zarządza wersjonowanym plikiem JSON pakietu katalogu dla kreatora akwarium. */
class CreatorBundle
{
    private const DIRECTORY = 'creator';

    public function __construct(
        private ExportCreatorBundle $exporter,
        private Settings $settings,
    ) {}

    public function currentVersion(): string
    {
        return $this->exporter->version();
    }

    /** @return array{version: string, url: string} */
    public function ensureBuilt(): array
    {
        $this->settings->forget(SettingKey::CreatorSimulation);
        $version = $this->currentVersion();
        $disk = Storage::disk('local');
        if (! $disk->exists($this->path($version))) {
            return $this->write();
        }

        return [
            'version' => $version,
            'url' => route('creator.bundle', ['version' => $version]),
        ];
    }

    /** @return array{version: string, url: string} */
    public function rebuild(): array
    {
        return $this->write();
    }

    public function contents(string $version): ?string
    {
        return Storage::disk('local')->get($this->path($version));
    }

    public function path(string $version): string
    {
        return self::DIRECTORY.'/catalog-'.$version.'.json';
    }

    /** @return array{version: string, url: string} */
    private function write(): array
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIRECTORY);
        $lock = fopen($disk->path(self::DIRECTORY.'/publish.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('Nie udało się otworzyć blokady publikacji pakietu kreatora.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Nie udało się zablokować publikacji pakietu kreatora.');
            }
            $this->settings->refresh();

            return $this->publish();
        } finally {
            fclose($lock);
        }
    }

    /** @return array{version: string, url: string} */
    private function publish(): array
    {
        $disk = Storage::disk('local');
        $data = $this->exporter->handle();
        $version = $data['version'];
        $path = $this->path($version);
        $payload = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (! $disk->put($temporary, $payload) || ! $disk->move($temporary, $path)) {
                throw new RuntimeException('Nie udało się opublikować pakietu kreatora.');
            }
        } finally {
            $disk->delete($temporary);
        }

        foreach ($disk->files(self::DIRECTORY) as $file) {
            $name = basename($file);
            if ($file !== $path && str_starts_with($name, 'catalog-') && str_ends_with($name, '.json')) {
                $disk->delete($file);
            }
        }

        return [
            'version' => $version,
            'url' => route('creator.bundle', ['version' => $version]),
        ];
    }
}
