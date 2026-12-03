<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Usuwa ręczny wpis przychodu/kosztu z rejestru operacyjnego (wpisy automatyczne nie podlegają ręcznemu usunięciu).
 */
class DeleteCashflowEntry
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, CashflowEntry $entry): void
    {
        $shop = Shop::findOrFail($entry->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        DB::transaction(function () use ($actor, $shop, $entry): void {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $locked = CashflowEntry::where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($entry->id);

            if ($locked->isAutomatic()) {
                throw ValidationException::withMessages([
                    'entry' => 'Wpis utworzony automatycznie przez zdarzenie sklepowe nie może zostać usunięty ręcznie.',
                ]);
            }

            activity()
                ->causedBy($actor)
                ->performedOn($lockedShop)
                ->withProperties([
                    'cashflow_entry_id' => $locked->id,
                    'category' => $locked->category->value,
                    'amount_gross_grosze' => $locked->amount_gross_grosze,
                    'description' => $locked->description,
                ])
                ->log("Usunięto ręczny wpis kosztów/przychodów #{$locked->id}.");

            $locked->delete();
        });
    }
}
