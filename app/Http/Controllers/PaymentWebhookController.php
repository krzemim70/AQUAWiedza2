<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Actions\HandlePaymentWebhook;
use App\Domain\Shops\Data\Payments\PaymentWebhookSignatureException;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\OnlinePayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Cienka warstwa HTTP dla webhooków operatora płatności i lokalnego symulatora płatności. */
class PaymentWebhookController
{
    public function handle(Request $request, HandlePaymentWebhook $webhook, string $provider): JsonResponse
    {
        if (strtolower($provider) === 'fake' && ! OnlinePayments::fakeAllowed()) {
            abort(404);
        }

        /** @var array<string, string> $headers */
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $first = $values[0] ?? null;
            if (is_string($first)) {
                $headers[$name] = $first;
            }
        }

        try {
            $event = $webhook->handle($provider, $request->getContent(), $headers, $request->ip());
        } catch (PaymentWebhookSignatureException) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        return response()->json([
            'status' => $event->status,
            'event_id' => $event->event_id,
        ], 200);
    }

    public function simulator(Request $request, string $providerTxId): Response
    {
        abort_unless(OnlinePayments::fakeAllowed(), 404);

        $intent = PaymentIntent::query()
            ->where('provider_tx_id', $providerTxId)
            ->where('user_id', $request->user()?->id)
            ->firstOrFail();

        $amount = number_format($intent->amount_grosze / 100, 2, ',', ' ').' zł';
        $ordersUrl = e(route('orders.index'));

        $html = '<!doctype html><html lang="pl"><head><meta charset="utf-8"><title>Symulator płatności | Aikwarium</title></head>'
            .'<body><main><h1>Symulator płatności testowej</h1>'
            .'<p>Transakcja: <strong>'.e((string) $intent->provider_tx_id).'</strong></p>'
            .'<p>Kwota: <strong>'.e($amount).'</strong> ('.e($intent->status).')</p>'
            .'<p><a href="'.$ordersUrl.'">Wróć do moich zamówień</a></p>'
            .'</main></body></html>';

        return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
