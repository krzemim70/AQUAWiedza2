<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Actions\DeleteCityShopAlert;
use App\Domain\Shops\Actions\RequestCityShopAlert;
use App\Domain\Shops\Contracts\CityShopAlerts;
use App\Domain\Shops\Data\CityShopAlertData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Zapis i usuwanie próśb „Powiadom mnie, gdy pojawi się sklep w moim mieście”. */
class CityShopAlertController
{
    public function store(Request $request, RequestCityShopAlert $action): RedirectResponse
    {
        $city = is_string($request->input('city')) ? $request->input('city') : '';

        try {
            $alert = $action->handle($request->user(), new CityShopAlertData($city));
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors(), 'cityAlert')->withInput();
        }

        return back()->with(
            'city_alert_status',
            "Zapisaliśmy prośbę dla miasta {$alert->city_label}. Wyślemy e-mail, gdy pojawi się tam sklep.",
        );
    }

    public function destroy(
        Request $request,
        int $alertId,
        CityShopAlerts $alerts,
        DeleteCityShopAlert $delete,
    ): RedirectResponse {
        $alert = $alerts->findForUser($request->user()->id, $alertId);
        abort_if($alert === null, 404);

        $delete->handle($request->user(), $alert);

        return to_route('account')->with('status', 'Usunięto prośbę o powiadomienie o sklepie w mieście.');
    }
}
