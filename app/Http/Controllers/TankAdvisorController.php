<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Actions\RunTank;
use App\Domain\Advisor\Engine\TankProfile;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\Aquarium\Actions\AddToLivestock;
use App\Domain\Aquarium\Actions\CheckLivestockFit;
use App\Domain\Aquarium\Data\LivestockData;
use App\Domain\Aquarium\LivestockFitWarning;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Http\Analytics\WebAnalytics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Ranking Tank dla własnego zbiornika użytkownika (`?tank=ID`, domyślnie pierwszy). Obcy zbiornik to 404. */
class TankAdvisorController
{
    public function show(Request $request, RunTank $run, Catalog $catalog, StructuredSpecs $structuredSpecs, ResolveAccess $access, PublicOffers $publicOffers, CheckLivestockFit $fit): View
    {
        $user = $request->user();
        $tanks = Tank::ownedBy($user)->orderBy('id')->get();
        $tank = $request->query->has('tank')
            ? Tank::ownedBy($user)->findOrFail($request->integer('tank'))
            : $tanks->first();

        if ($tank === null || $tank->size_band === null) {
            app(WebAnalytics::class)->record(FunnelEvent::AdvisorStart, ['mode' => 'tank'], $request);

            return view('advisor.tank', ['tanks' => $tanks, 'tank' => $tank]);
        }

        app(WebAnalytics::class)->record(FunnelEvent::AdvisorStart, ['mode' => 'tank'], $request);
        $ranking = $run->handle(new TankProfile($tank->size_band, $tank->fish_size_band, $tank->temp_band, $tank->ph_band, $tank->type->value));
        app(WebAnalytics::class)->record(FunnelEvent::AdvisorResult, ['mode' => 'tank'], $request);

        // Opis ma tylko wyróżniona karta: zwycięzca albo wskazana przez użytkownika karta z grupy równorzędnych.
        $group = array_map(fn ($m) => $m->record->id, $ranking->topGroup());
        $wanted = $request->query('card');
        $cardId = $ranking->topCount === 1 ? ($group[0] ?? null) : (in_array($wanted, $group, true) ? $wanted : null);
        $card = $cardId !== null && $access->handle($user, Feature::TankHitDescription)->allowed
            ? $catalog->find(Area::Fauna, $cardId)
            : null;
        $cardSpec = $cardId !== null ? $structuredSpecs->find(Area::Fauna, $cardId) : null;

        // oferty sklepów tylko dla jednoznacznego zwycięzcy
        $winner = $ranking->topCount === 1 ? ($group[0] ?? null) : null;
        $offers = $winner === null ? [] : ($publicOffers->forRecords(Area::Fauna, [$winner])[$winner] ?? []);

        // plakietka „Uwagi dla Twojej obsady”; kolejność rankingu bez zmian
        $stockNotes = $access->handle($user, Feature::CompatibilityCheck)->allowed
            ? $fit->notes($user, $tank, array_map(fn ($m) => $m->record->id, $ranking->matches))
            : [];

        return view('advisor.tank', ['tanks' => $tanks, 'tank' => $tank, 'ranking' => $ranking, 'card' => $card, 'cardSpec' => $cardSpec, 'offers' => $offers, 'stockNotes' => $stockNotes]);
    }

    /** Dodaje wskazany gatunek (zwycięzcę Doradcy) do obsady własnego zbiornika. */
    public function addToLivestock(Request $request, AddToLivestock $add, Catalog $catalog): RedirectResponse|View
    {
        $data = $request->validate([
            'tank' => ['required', 'integer'],
            'species' => ['required', 'string', 'max:64'],
            'request_key' => ['sometimes', 'required', 'uuid'],
        ]);
        try {
            $add->handle($request->user(), (int) $data['tank'], new LivestockData(Area::Fauna, $data['species'], 1), $data['request_key'] ?? null, $request->boolean('acknowledge'));
        } catch (LivestockFitWarning $warning) {
            return view('aquarium.confirm-add', [
                'report' => $warning->report,
                'name' => $catalog->find(Area::Fauna, $data['species'])->name,
                'action' => route('advisor.livestock'),
                'fields' => $data,
                'cancelUrl' => route('advisor.tank', ['tank' => $data['tank']]),
            ]);
        }

        return redirect()->route('advisor.tank', ['tank' => $data['tank']])->with('status', 'Dodano gatunek do obsady.');
    }
}
