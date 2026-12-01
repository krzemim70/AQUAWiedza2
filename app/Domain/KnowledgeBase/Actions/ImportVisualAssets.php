<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Models\Record;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;

class ImportVisualAssets
{
    /** @throws JsonException */
    public function handle(string $manifest): int
    {
        $contents = is_file($manifest) ? file_get_contents($manifest) : false;
        if ($contents === false) {
            throw new DomainException('Nie można odczytać manifestu.');
        }

        $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! isset($data['assets']) || ! is_array($data['assets']) || ! array_is_list($data['assets'])) {
            throw new DomainException('Manifest musi zawierać listę assets.');
        }

        $rows = [];
        foreach ($data['assets'] as $index => $asset) {
            if (! is_array($asset)) {
                throw new DomainException('Niepoprawna pozycja manifestu: '.($index + 1));
            }
            $asset = Validator::make($asset, [
                'id' => ['required', 'string', 'max:64'],
                'kind' => ['required', Rule::in(['alpha', 'glb', 'sand'])],
                'path' => ['required', 'string', 'max:512', 'regex:~\Acreator/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:webp|ktx2|glb)\z~'],
                'scale_cm' => ['nullable', 'numeric', 'gt:0'],
                'licence' => ['required', Rule::in(['own_photo', 'manufacturer_consent', 'cc0', 'cc_by_4'])],
                'author' => ['required', 'string', 'max:255'],
                'source' => ['required', 'string', 'max:512'],
                'attribution_required' => ['required', 'boolean'],
                'verified' => ['required', 'accepted'],
                'publication' => ['required', 'accepted'],
                'modification' => ['required', 'accepted'],
                'frame_export' => ['required', 'accepted'],
            ])->validate();

            $path = $asset['path'];
            $isGlb = str_ends_with($path, '.glb');
            if (($asset['kind'] === 'sand' && ! str_ends_with($path, '.webp')) || $isGlb !== ($asset['kind'] === 'glb') || ($asset['licence'] === 'cc_by_4' && ! $asset['attribution_required'])) {
                throw new DomainException("Niepoprawny typ pliku lub wymóg atrybucji: $path.");
            }
            $recordId = Record::query()->where('legacy_id', $asset['id'])->whereHas('activeEntry')->value('id');
            if ($recordId === null) {
                throw new DomainException("Brak rekordu w aktywnym katalogu: {$asset['id']}.");
            }
            $key = $recordId.':'.$asset['kind'];
            if (isset($rows[$key])) {
                throw new DomainException("Powtórzony rodzaj zasobu dla {$asset['id']}.");
            }

            $file = Storage::disk('public')->path($path);
            if (! is_file($file) || ! is_readable($file) || ($digest = hash_file('sha256', $file)) === false) {
                throw new DomainException("Brak lokalnego pliku: $path.");
            }

            $row = [
                'record_id' => $recordId,
                'kind' => $asset['kind'],
                'path' => $path,
                'scale_cm' => isset($asset['scale_cm']) ? (float) $asset['scale_cm'] : null,
                'licence' => $asset['licence'],
                'attribution_required' => (bool) $asset['attribution_required'],
                'author' => trim($asset['author']),
                'source' => trim($asset['source']),
                'verified' => true,
            ];
            $rows[$key] = $row + ['revision' => hash('sha256', $digest.json_encode($row, JSON_THROW_ON_ERROR))];
        }

        DB::transaction(function () use ($rows): void {
            foreach (array_chunk(array_values($rows), 100) as $chunk) {
                DB::table('asset_provenance')->upsert($chunk, ['record_id', 'kind']);
            }
        }, attempts: 3);

        return count($rows);
    }
}
