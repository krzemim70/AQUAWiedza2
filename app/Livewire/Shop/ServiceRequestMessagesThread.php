<?php

namespace App\Livewire\Shop;

use App\Domain\Shops\Services\Actions\MarkServiceRequestMessagesRead;
use App\Domain\Shops\Services\Actions\SendServiceRequestMessage;
use App\Domain\Shops\Services\Data\ServiceRequestMessageData;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Policies\ServiceRequestPolicy;
use App\Domain\Shops\Services\ServiceRequestMessages;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Wątek wiadomości zgłoszenia usługi w panelu sklepu: odczyt, oznaczenie jako przeczytane i wysyłka odpowiedzi. */
class ServiceRequestMessagesThread extends Component
{
    #[Locked]
    public int $serviceRequestId;

    public string $body = '';

    public string $statusMessage = '';

    public function mount(ServiceRequest $record): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        $this->serviceRequestId = $record->id;
        app(ServiceRequestPolicy::class)->view($user, $record, ServiceRequestMessageAuthor::Shop)->authorize();
        app(MarkServiceRequestMessagesRead::class)->handle($user, $record, ServiceRequestMessageAuthor::Shop);
    }

    public function send(): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        $serviceRequest = ServiceRequest::with('shop')->findOrFail($this->serviceRequestId);

        app(SendServiceRequestMessage::class)->handle(
            $user,
            $serviceRequest,
            new ServiceRequestMessageData($this->body),
            ServiceRequestMessageAuthor::Shop,
        );

        $this->body = '';
        $this->statusMessage = 'Wiadomość została wysłana.';
        $this->resetErrorBag();
    }

    public function render(): View
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        $serviceRequest = ServiceRequest::with(['shop', 'messages', 'contact'])->findOrFail($this->serviceRequestId);
        $policy = app(ServiceRequestPolicy::class);
        $policy->view($user, $serviceRequest, ServiceRequestMessageAuthor::Shop)->authorize();
        $sendDecision = $policy->sendMessage($user, $serviceRequest, ServiceRequestMessageAuthor::Shop);

        return view('livewire.shop.service-request-messages-thread', [
            'serviceRequest' => $serviceRequest,
            'canSend' => $sendDecision->allowed(),
            'sendReason' => $sendDecision->message(),
            'maxLength' => app(ServiceRequestMessages::class)->maxLength(),
            'tz' => (string) config('app.display_timezone'),
        ]);
    }
}
