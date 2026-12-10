<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\CancelProTrial;
use App\Domain\IdentityAccess\Actions\StartProTrial;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Obsługa uruchomienia i natychmiastowej rezygnacji z jednorazowego okresu próbnego Pro na stronie. */
class ProTrialController
{
    public function start(Request $request, StartProTrial $start): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $updated = $start->handle($user);
        $until = $updated->fishroom_ends_at?->timezone((string) config('app.display_timezone'))->format('d.m.Y');

        return back()->with(
            'status',
            $until !== null
                ? "Okres próbny Pro został uruchomiony (do {$until})."
                : 'Okres próbny Pro został uruchomiony.',
        );
    }

    public function cancel(Request $request, CancelProTrial $cancel): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $cancel->handle($user);

        return back()->with(
            'status',
            'Okres próbny Pro został zakończony. Twoje dane zostały zachowane (pozycje ponad limit Free są tylko do odczytu).',
        );
    }
}
