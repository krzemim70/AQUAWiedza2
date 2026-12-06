<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Notifications\ResetPasswordNotice;
use App\Domain\IdentityAccess\Notifications\VerifyEmailNotice;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Models\DailyReport;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\Notifications\DailyReportNotice;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Domain\Shops\Notifications\ShopTermsChangedNotice;
use App\Models\User;
use Illuminate\Http\Response;

class MailPreviewController
{
    public function __invoke(string $rodzaj): Response
    {
        abort_unless(app()->isLocal(), 404);

        $user = new User(['email' => 'podglad@example.test']);
        $user->id = 0;

        $shop = new Shop(['name' => 'Zielone Akwarium']);
        $shop->id = 12;
        $order = new Order([
            'id' => 42, 'shop_id' => $shop->id, 'total_grosze' => 12450,
            'ean13' => '5900000000423', 'rejection_code' => 'brak_aktualnej_oferty',
            'adjustment_reason' => 'Część zamówionej ilości jest chwilowo niedostępna.',
            'customer_due_at' => now()->addHours(12), 'pickup_due_at' => now()->addDays(2),
            'note' => 'Upłynął termin odbioru zamówienia.',
        ]);
        $order->setRelation('shop', $shop);
        $order->setRelation('location', new Location([
            'name' => 'Placówka Główna', 'address' => 'Rynek 1', 'city' => 'Poznań', 'opening_hours' => 'Pon.-pt. 10:00-18:00',
        ]));

        $notice = match ($rodzaj) {
            'weryfikacja' => new VerifyEmailNotice((int) SettingKey::ActivationLifetime->default()),
            'reset-hasla' => new ResetPasswordNotice('przykladowy-token'),
            'nowe-zamowienie' => new OrderNotice($order, 'submitted'),
            'zamowienie-korekta' => new OrderNotice($order, 'adjusted'),
            'zamowienie-korekta-zaakceptowana' => new OrderNotice($order, 'adjustment_accepted'),
            'zamowienie-potwierdzone' => new OrderNotice($order, 'confirmed'),
            'zamowienie-odrzucone' => new OrderNotice($order, 'rejected'),
            'zamowienie-gotowe' => new OrderNotice($order, 'ready'),
            'zamowienie-wyslane' => new OrderNotice(
                tap(clone $order, static function (Order $shippedOrder): void {
                    $shippedOrder->fulfilment_method = FulfilmentMethod::Shipping;
                    $shippedOrder->shipping_method_name = 'Kurier';
                    $shippedOrder->shipping_carrier = 'DPD';
                    $shippedOrder->tracking_number = 'DPD1234567890PL';
                }),
                'shipped',
            ),
            'zamowienie-wygasle' => new OrderNotice($order, 'expired'),
            'raport-dobowy' => new DailyReportNotice($shop, new DailyReport([
                'business_date' => now(config('app.display_timezone'))->subDay()->toDateString(),
                'data' => [
                    'orders' => array_fill_keys(array_column(OrderState::cases(), 'value'), 2),
                    'pieces' => ['reserved' => 8, 'released' => 2, 'issued' => 4],
                    'payments_grosze' => 24900,
                ],
            ])),
            'regulamin-sklepow' => new ShopTermsChangedNotice(new ShopTermsVersion([
                'version' => '2.0',
                'title' => 'Regulamin dla Sklepów',
                'summary' => 'Aktualizacja zasad realizacji zamówień i terminów odbioru.',
                'body' => 'Pełna treść regulaminu dla sklepów.',
                'effective_from' => now()->addDays(15),
            ])),
            default => abort(404),
        };

        return response((string) $notice->toMail($user)->render())
            ->header('Cache-Control', 'no-store');
    }
}
