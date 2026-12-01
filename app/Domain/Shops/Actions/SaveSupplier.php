<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Nip;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\SupplierData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\Supplier;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy lub aktualizuje dostawcę (hurtownię / hodowcę) w kartotece sklepu.
 * Porządek blokad: `Shop`.
 */
class SaveSupplier
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Shop $shop, SupplierData $data, ?Supplier $supplier = null): Supplier
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        if ($supplier !== null && $supplier->shop_id !== $shop->id) {
            throw new AuthorizationException('Dostawca należy do innego sklepu.');
        }

        $name = trim($data->name);
        $email = $data->email === null ? null : trim($data->email);
        $email = $email === '' ? null : $email;
        $phone = $data->phone === null ? null : trim($data->phone);
        $phone = $phone === '' ? null : $phone;
        $nipRaw = $data->nip === null ? null : trim($data->nip);
        $nip = ($nipRaw === null || $nipRaw === '') ? null : Nip::normalize($nipRaw);

        Validator::make([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'default_payment_days' => $data->defaultPaymentDays,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'default_payment_days' => ['required', 'integer', 'min:0', 'max:365'],
        ], [], [
            'name' => 'nazwa dostawcy',
            'email' => 'adres e-mail',
            'phone' => 'telefon',
            'default_payment_days' => 'domyślny termin płatności',
        ])->validate();

        if ($nip !== null && ! Nip::isValid($nip)) {
            throw ValidationException::withMessages(['nip' => 'Podaj poprawny 10-cyfrowy numer NIP dostawcy.']);
        }

        return DB::transaction(function () use ($actor, $shop, $supplier, $name, $nip, $email, $phone, $data): Supplier {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $shop);

            if ($supplier === null) {
                return Supplier::create([
                    'shop_id' => $shop->id,
                    'name' => $name,
                    'nip' => $nip,
                    'email' => $email,
                    'phone' => $phone,
                    'default_payment_days' => $data->defaultPaymentDays,
                    'active' => $data->active,
                ]);
            }

            $locked = Supplier::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($supplier->id);
            $locked->forceFill([
                'name' => $name,
                'nip' => $nip,
                'email' => $email,
                'phone' => $phone,
                'default_payment_days' => $data->defaultPaymentDays,
                'active' => $data->active,
            ])->save();

            return $locked->refresh();
        });
    }
}
