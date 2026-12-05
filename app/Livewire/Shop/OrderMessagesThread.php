<?php

namespace App\Livewire\Shop;

use App\Domain\Shops\Actions\MarkOrderMessagesRead;
use App\Domain\Shops\Actions\SendOrderMessage;
use App\Domain\Shops\Data\OrderMessageData;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\OrderMessages;
use App\Domain\Shops\Policies\OrderMessagePolicy;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Wątek wiadomości zamówienia w panelu sklepu: odczyt, oznaczenie jako przeczytane i wysyłka odpowiedzi. */
class OrderMessagesThread extends Component
{
    #[Locked]
    public int $orderId;

    public string $body = '';

    public string $statusMessage = '';

    public function mount(Order $record): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        $this->orderId = $record->id;
        app(OrderMessagePolicy::class)->view($user, $record, OrderMessageAuthor::Shop)->authorize();
        app(MarkOrderMessagesRead::class)->handle($user, $record, OrderMessageAuthor::Shop);
    }

    public function send(): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            abort(403);
        }

        $order = Order::findOrFail($this->orderId);

        app(SendOrderMessage::class)->handle(
            $user,
            $order,
            new OrderMessageData($this->body),
            OrderMessageAuthor::Shop,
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

        $order = Order::with(['messages', 'contact'])->findOrFail($this->orderId);
        $policy = app(OrderMessagePolicy::class);
        $policy->view($user, $order, OrderMessageAuthor::Shop)->authorize();
        $sendDecision = $policy->send($user, $order, OrderMessageAuthor::Shop);

        return view('livewire.shop.order-messages-thread', [
            'order' => $order,
            'canSend' => $sendDecision->allowed(),
            'sendReason' => $sendDecision->message(),
            'maxLength' => app(OrderMessages::class)->maxLength(),
            'tz' => (string) config('app.display_timezone'),
        ]);
    }
}
