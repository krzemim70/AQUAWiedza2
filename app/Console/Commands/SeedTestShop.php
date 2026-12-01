<?php

namespace App\Console\Commands;

use App\Domain\Shops\Actions\SeedTestShop as SeedTestShopAction;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SeedTestShop extends Command
{
    protected $signature = 'shops:seed-test';

    protected $description = 'Zakłada lub aktualizuje sklep testowy (wyłącznie lokalnie i w testach).';

    public function handle(SeedTestShopAction $action): int
    {
        if (! app()->isLocal() && ! app()->runningUnitTests()) {
            $this->error('Polecenie shops:seed-test działa wyłącznie w środowisku lokalnym lub testowym.');

            return self::FAILURE;
        }

        try {
            $result = $action->handle();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error((string) $message);
                }
            }

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sklep testowy został przygotowany.');
        $this->line("Sklep: {$result->shopName} (slug: {$result->shopSlug})");
        $this->line("Placówki: {$result->locationsCount}");
        $this->line("Oferty „Na stanie”: {$result->inStockOffersCount} (dostępne od ręki: {$result->inStockAvailableOffersCount})");
        $this->line("Oferty „Do potwierdzenia”: {$result->toConfirmOffersCount}");
        $this->line("Miejscowości dostawy: {$result->localitiesCount}");
        $this->line("Konto właściciela: {$result->ownerEmail}");
        $this->line("Konto klienta: {$result->customerEmail}");

        if ($result->adminEmail !== null) {
            $this->line("Lokalny administrator w zespole sklepu: {$result->adminEmail}");
        }

        if (! $result->hasActiveCatalog) {
            $this->warn('Brak aktywnej partii katalogu — nie utworzono ofert.');
        }

        return self::SUCCESS;
    }
}
