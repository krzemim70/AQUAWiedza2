<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Topic;
use App\Domain\Shops\Policies\ReviewPolicy;
use App\Domain\Shops\Services\Actions\CancelServiceRequest;
use App\Domain\Shops\Services\Actions\MarkServiceRequestMessagesRead;
use App\Domain\Shops\Services\Actions\SendServiceRequestMessage;
use App\Domain\Shops\Services\Data\ServiceRequestMessageData;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Policies\ServiceRequestPolicy;
use App\Domain\Shops\Services\ServiceRequestMessages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Strefa klienta: lista i szczegóły własnych zgłoszeń usług, anulowanie, wątek wiadomości i preferencje powiadomień. */
class CustomerServiceRequestController
{
    public function index(Request $request, ServiceRequestMessages $messages): View
    {
        $user = $request->user();
        $requests = ServiceRequest::withoutGlobalScopes()
            ->with('shop')
            ->where('user_id', $user->id)
            ->latest('id')
            ->get();

        $requestIds = array_values(array_map('intval', $requests->pluck('id')->all()));
        $unreadByRequest = $messages->unreadCountsByRequestForCustomer($user->id, $requestIds);

        return view('service-requests.index', [
            'serviceRequests' => $requests,
            'unreadByRequest' => $unreadByRequest,
            'totalUnreadMessages' => array_sum($unreadByRequest),
        ]);
    }

    public function show(
        Request $request,
        int $serviceRequest,
        ServiceRequestPolicy $policy,
        MarkServiceRequestMessagesRead $markRead,
        ServiceRequestMessages $messages,
        ReviewPolicy $reviews,
    ): View {
        $user = $request->user();
        $model = ServiceRequest::withoutGlobalScopes()
            ->with(['shop', 'offer', 'contact', 'events', 'messages'])
            ->where('user_id', $user->id)
            ->findOrFail($serviceRequest);

        $markRead->handle($user, $model, ServiceRequestMessageAuthor::Customer);
        $model->load('messages');

        $sendDecision = $policy->sendMessage($user, $model, ServiceRequestMessageAuthor::Customer);

        return view('service-requests.show', [
            'serviceRequest' => $model,
            'canReview' => $reviews->submitService($user, $model)->allowed(),
            'canCancel' => Gate::forUser($user)->allows('cancel', $model),
            'canSendMessage' => $sendDecision->allowed(),
            'sendMessageReason' => $sendDecision->message(),
            'messageMaxLength' => $messages->maxLength(),
        ]);
    }

    public function cancel(Request $request, int $serviceRequest, CancelServiceRequest $cancel): RedirectResponse
    {
        $user = $request->user();
        $model = ServiceRequest::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->findOrFail($serviceRequest);

        $reason = is_string($request->input('reason')) ? $request->input('reason') : null;
        $cancel->handle($user, $model, $reason);

        return redirect()
            ->route('account.service-requests.show', $model->id)
            ->with('status', 'Zgłoszenie usługi zostało anulowane.');
    }

    public function storeMessage(Request $request, int $serviceRequest, SendServiceRequestMessage $send): RedirectResponse
    {
        $model = ServiceRequest::withoutGlobalScopes()->findOrFail($serviceRequest);

        $data = $request->validate([
            'body' => ['required', 'string'],
        ], [
            'body.required' => 'Wpisz treść wiadomości.',
            'body.string' => 'Wpisz treść wiadomości jako tekst.',
        ]);

        $send->handle(
            $request->user(),
            $model,
            new ServiceRequestMessageData((string) $data['body']),
            ServiceRequestMessageAuthor::Customer,
        );

        return redirect(route('account.service-requests.show', $model->id).'#wiadomosci')
            ->with('status', 'Wiadomość została wysłana.');
    }

    public function updatePreferences(
        Request $request,
        SaveNotificationPreference $save,
        ResolveAccess $access,
    ): RedirectResponse {
        $request->validate([
            'service_requests_email' => ['required', 'boolean'],
            'service_requests_push' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $email = $request->boolean('service_requests_email');
        $push = $access->handle($user, Feature::PushNotifications)->allowed && $request->has('service_requests_push')
            ? $request->boolean('service_requests_push')
            : null;

        $save->handle($user, Topic::ServiceRequests, email: $email, push: $push);

        return to_route('account')->with('status', 'Zapisano ustawienia powiadomień o zgłoszeniach usług.');
    }
}
