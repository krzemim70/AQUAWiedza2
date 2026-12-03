<?php

namespace App\Domain\Shops\Models;

/** Kategoria operacyjna przychodu lub rozchodu sklepu (nie stanowi klasyfikacji podatkowej KPiR). */
enum CashflowCategory: string
{
    case CounterSale = 'counter_sale';
    case CounterSaleVoid = 'counter_sale_void';
    case OnlineOrder = 'online_order';
    case PickupOrder = 'pickup_order';
    case Refund = 'refund';
    case PlatformCommission = 'platform_commission';
    case StockPurchase = 'stock_purchase';
    case StockLoss = 'stock_loss';
    case Service = 'service';
    case Electricity = 'electricity';
    case Water = 'water';
    case Rent = 'rent';
    case TaxesZus = 'taxes_zus';
    case Packaging = 'packaging';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CounterSale => 'Sprzedaż z lady',
            self::CounterSaleVoid => 'Storno sprzedaży z lady',
            self::OnlineOrder => 'Zamówienie online',
            self::PickupOrder => 'Zamówienie (odbiór w sklepie)',
            self::Refund => 'Zwrot dla klienta',
            self::PlatformCommission => 'Prowizja platformy',
            self::StockPurchase => 'Zakup towaru (PZ)',
            self::StockLoss => 'Strata magazynowa (RW)',
            self::Service => 'Usługa / serwis',
            self::Electricity => 'Prąd',
            self::Water => 'Woda',
            self::Rent => 'Czynsz / lokal',
            self::TaxesZus => 'ZUS / podatki',
            self::Packaging => 'Worki / tlen / opakowania',
            self::Other => 'Inne',
        };
    }

    /** Kategorie generowane wyłącznie automatycznie ze zdarzeń sprzedaży, zwrotów, prowizji i strat. */
    public function isAutomaticOnly(): bool
    {
        return match ($this) {
            self::CounterSale,
            self::CounterSaleVoid,
            self::OnlineOrder,
            self::PickupOrder,
            self::Refund,
            self::PlatformCommission,
            self::StockLoss => true,
            default => false,
        };
    }

    /** Kategorie kosztów stałych (pomocne przy wyliczaniu wyniku operacyjnego). */
    public function isFixedOperatingCost(): bool
    {
        return match ($this) {
            self::Electricity,
            self::Water,
            self::Rent,
            self::TaxesZus,
            self::Packaging,
            self::Service,
            self::Other => true,
            default => false,
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $out = [];
        foreach (self::cases() as $case) {
            $out[$case->value] = $case->label();
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function manualExpenseOptions(): array
    {
        return [
            self::Electricity->value => self::Electricity->label(),
            self::Water->value => self::Water->label(),
            self::Rent->value => self::Rent->label(),
            self::TaxesZus->value => self::TaxesZus->label(),
            self::Packaging->value => self::Packaging->label(),
            self::StockPurchase->value => self::StockPurchase->label(),
            self::Service->value => self::Service->label(),
            self::Other->value => self::Other->label(),
        ];
    }

    /** @return array<string, string> */
    public static function manualIncomeOptions(): array
    {
        return [
            self::Service->value => self::Service->label(),
            self::Other->value => self::Other->label(),
        ];
    }
}
