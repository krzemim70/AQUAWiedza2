<?php

namespace App\Http\Controllers;

use App\Domain\Seo\StructuredData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\ListShopReviews;
use App\Domain\Shops\Actions\SubmitReview;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Contracts\ShopRatings;
use App\Domain\Shops\Data\ReviewData;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Policies\ReviewPolicy;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\ShopSlug;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ShopReviewController
{
    public function create(Request $request, Order $order, ReviewPolicy $policy, Settings $settings): View
    {
        $policy->submit($request->user(), $order)->authorize();

        return view('orders.review', [
            'shopName' => $order->shop->name,
            'backUrl' => route('orders.show', $order->id),
            'backLabel' => 'Wróć do zamówienia',
            'formAction' => route('orders.review.store', $order->id),
            'maxLength' => (int) $settings->get(SettingKey::ShopReviews)['max_length'],
        ]);
    }

    public function createForService(Request $request, int $serviceRequest, ReviewPolicy $policy, Settings $settings): View
    {
        $model = ServiceRequest::withoutGlobalScopes()->with('shop')->where('user_id', $request->user()->id)->findOrFail($serviceRequest);
        $policy->submitService($request->user(), $model)->authorize();

        return view('orders.review', [
            'shopName' => $model->shop->name,
            'backUrl' => route('account.service-requests.show', $model->id),
            'backLabel' => 'Wróć do zgłoszenia usługi',
            'formAction' => route('account.service-requests.review.store', $model->id),
            'maxLength' => (int) $settings->get(SettingKey::ShopReviews)['max_length'],
        ]);
    }

    public function storeForService(Request $request, int $serviceRequest, SubmitReview $submit): RedirectResponse
    {
        $model = ServiceRequest::withoutGlobalScopes()->where('user_id', $request->user()->id)->findOrFail($serviceRequest);
        $data = $request->validate([
            'rating' => ['required', 'integer'],
            'comment' => ['nullable', 'string'],
        ], [
            'rating.required' => 'Wybierz ocenę od 1 do 5.',
            'rating.integer' => 'Wybierz ocenę od 1 do 5.',
            'comment.string' => 'Wpisz komentarz jako tekst.',
        ]);
        $submit->handle($request->user(), $model, new ReviewData((int) $data['rating'], $data['comment'] ?? null));

        return to_route('account.service-requests.show', $model->id)->with('status', 'Opinia o firmie została dodana.');
    }

    public function store(Request $request, int $order, SubmitReview $submit): RedirectResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($order);
        $data = $request->validate([
            'rating' => ['required', 'integer'],
            'comment' => ['nullable', 'string'],
        ], [
            'rating.required' => 'Wybierz ocenę od 1 do 5.',
            'rating.integer' => 'Wybierz ocenę od 1 do 5.',
            'comment.string' => 'Wpisz komentarz jako tekst.',
        ]);
        $submit->handle($request->user(), $order, new ReviewData((int) $data['rating'], $data['comment'] ?? null));

        return to_route('orders.show', $order->id)->with('status', 'Opinia o sklepie została dodana.');
    }

    public function redirectLegacy(Request $request, int $id, PublicShops $publicShops): RedirectResponse|Response
    {
        $resolved = $publicShops->resolveById($id);
        if ($resolved === null) {
            abort(404);
        }

        if (in_array($resolved['state'], [ShopState::Suspended, ShopState::Ended], true)) {
            return $this->goneResponse();
        }

        abort_if($resolved['state'] !== ShopState::Active, 404);

        $target = route('shops.reviews.index', $resolved['slug']);
        $query = $request->getQueryString();
        if ($query !== null && $query !== '') {
            $target .= '?'.$query;
        }

        return redirect()->to($target, 301);
    }

    public function index(Request $request, string $shop, ListShopReviews $reviews, ShopRatings $ratings): View|Response
    {
        $model = Shop::query()->where('slug', ShopSlug::normalize($shop))->first();
        if ($model === null) {
            abort(404);
        }

        if (in_array($model->state, [ShopState::Suspended, ShopState::Ended], true)) {
            return $this->goneResponse();
        }

        abort_if($model->state !== ShopState::Active, 404);

        $rawPage = $request->query('page');
        $page = is_scalar($rawPage) && ctype_digit((string) $rawPage) && (int) $rawPage >= 1
            ? (int) $rawPage
            : 1;
        $baseUrl = route('shops.reviews.index', $model->slug);
        $canonicalUrl = $page > 1 ? $baseUrl.'?page='.$page : $baseUrl;
        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
            ['name' => $model->name, 'url' => route('shops.show', $model->slug)],
            ['name' => 'Opinie', 'url' => $baseUrl],
        ];

        return view('shops.reviews', [
            'shop' => $model,
            'reviews' => $reviews->handle($model),
            'rating' => $ratings->forShops([$model->id])[$model->id],
            'canonicalUrl' => $canonicalUrl,
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => StructuredData::breadcrumbs($breadcrumbs),
        ]);
    }

    private function goneResponse(): Response
    {
        return response()->view('errors.410', [
            'heading' => 'Ten sklep nie jest już dostępny',
            'description' => 'Strona sklepu została zawieszona lub zamknięta. Aktualne oferty innych sklepów znajdziesz w katalogu.',
        ], 410);
    }
}
