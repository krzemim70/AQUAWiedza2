<?php

namespace App\Http\Controllers;

use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Analytics\WebAnalytics;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AdvisorController
{
    public function __invoke(Request $request, ResolveAccess $access, Settings $settings): View|RedirectResponse
    {
        $query = $request->query();
        if (array_key_exists('tank', $query)) {
            return redirect()->route('advisor.tank', array_intersect_key($query, ['tank' => true, 'card' => true]));
        }

        app(WebAnalytics::class)->record(FunnelEvent::AdvisorStart, ['mode' => 'hub'], $request);

        return view('advisor.index', [
            'creatorEnabled' => (bool) $settings->get(SettingKey::CreatorEnabled),
            'guidedAccess' => $access->handle($request->user(), Feature::GuidedAdvisor),
            'tankAccess' => $access->handle($request->user(), Feature::TankRanking),
            'quickAccess' => $access->handle($request->user(), Feature::DropSelection),
            'togetherAccess' => $access->handle($request->user(), Feature::PublicTogether),
        ]);
    }
}
