<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\CreatorBundle;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/** Serwuje niezmienny pakiet katalogu kreatora (lub przekierowuje ze starej wersji na bieżącą). */
class CreatorBundleController
{
    public function __invoke(string $version, CreatorBundle $bundle, Settings $settings): Response|RedirectResponse
    {
        $current = $bundle->ensureBuilt()['version'];
        $contents = null;
        if ($version === $current) {
            $contents = $bundle->contents($version);
            if ($contents === null) {
                $settings->refresh();
                $current = $bundle->ensureBuilt()['version'];
            }
        }

        if ($version !== $current) {
            return redirect()
                ->route('creator.bundle', ['version' => $current])
                ->header('Cache-Control', 'no-store');
        }

        $contents ??= $bundle->contents($version);
        abort_if($contents === null, 503);

        return response($contents, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => $settings->get(SettingKey::CreatorSimulation) === true
                ? 'no-store'
                : 'public, max-age=31536000, immutable',
        ]);
    }
}
