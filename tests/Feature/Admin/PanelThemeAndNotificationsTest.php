<?php

use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\Tier;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\SaveRecordSpec;
use App\Domain\KnowledgeBase\Actions\VerifyRecordSpec;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\PreviewOfferImport;
use App\Domain\Shops\Actions\StartOfferImport;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\ShopState;
use App\Filament\StatusBadges;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Notifications\DatabaseNotification as FilamentDatabaseNotification;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;

it('configures brand palette, local Inter font, shortcuts, bell notifications and shop groups on both panels', function () {
    $adminPanel = Filament::getPanel('admin');
    $shopPanel = Filament::getPanel('shop');

    foreach ([$adminPanel, $shopPanel] as $panel) {
        $colors = $panel->getColors();

        expect($colors['primary'])->toBe(Color::hex('#176b68'))
            ->and($colors['danger'])->toBe(Color::hex('#943432'))
            ->and($colors['gray'])->toBeArray()->toHaveCount(11)
            ->and($panel->getFontFamily())->toBe('Inter')
            ->and($panel->getFontProvider())->toBe(LocalFontProvider::class)
            ->and($panel->getViteTheme())->toBe('resources/css/filament/admin/theme.css')
            ->and($panel->hasDatabaseNotifications())->toBeTrue()
            ->and($panel->hasLazyLoadedDatabaseNotifications())->toBeTrue()
            ->and($panel->getDatabaseNotificationsPollingInterval())->toBe('60s')
            ->and($panel->getGlobalSearchKeyBindings())->toBe(['command+k', 'ctrl+k'])
            ->and($panel->isSidebarCollapsibleOnDesktop())->toBeTrue()
            ->and($panel->hasUnsavedChangesAlerts())->toBeTrue()
            ->and($panel->getFavicon())->toContain('icons/aikwarium-icon.svg');
    }

    expect($adminPanel->getWidgets())->not->toContain(FilamentInfoWidget::class)
        ->and($shopPanel->getNavigationGroups())->toBe(['Sprzedaż', 'Magazyn', 'Analizy i opinie', 'Sklep']);
});

it('maps domain enums to consistent status colors and heroicons', function () {
    expect(StatusBadges::color(OrderState::New))->toBe('warning')
        ->and(StatusBadges::color(OrderState::Ready))->toBe('success')
        ->and(StatusBadges::color(OrderState::Rejected))->toBe('danger')
        ->and(StatusBadges::color(ShopState::Active))->toBe('success')
        ->and(StatusBadges::color(OfferState::Published))->toBe('success')
        ->and(StatusBadges::color(RecordSpecStatus::Disabled))->toBe('danger')
        ->and(StatusBadges::color(Area::Fauna))->toBe('info')
        ->and(StatusBadges::color(Tier::Fishroom))->toBe('primary')
        ->and(StatusBadges::icon(OrderState::New))->toBeInstanceOf(Heroicon::class)
        ->and(StatusBadges::icon(ShopState::Verification))->toBeInstanceOf(Heroicon::class)
        ->and(StatusBadges::icon(OfferState::Draft))->toBeInstanceOf(Heroicon::class)
        ->and(StatusBadges::icon(RecordSpecStatus::Verified))->toBeInstanceOf(Heroicon::class)
        ->and(StatusBadges::icon(Area::Care))->toBeInstanceOf(Heroicon::class)
        ->and(StatusBadges::icon(Tier::Tank))->toBeInstanceOf(Heroicon::class)
        ->and(StatusBadges::color('unknown'))->toBe('gray')
        ->and(StatusBadges::icon('unknown'))->toBeNull();
});

it('sends filament database notification to shop members without customer contact details when cart is submitted', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 20]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Morski');
    $staff = staffOf($shop, $owner);
    $suspendedStaff = staffOf($shop, $owner);
    $suspendedStaff->forceFill(['suspended_at' => now()])->save();
    [, $otherOwner] = openShop('7740001454', 'Inny Sklep');

    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0]);

    $customer = User::factory()->create([
        'name' => 'TajnyNickKlienta',
        'email' => 'tajny.klient@example.test',
    ]);

    app(ChangeCart::class)->handle($customer, $offer->id, 2);
    $orders = app(SubmitCart::class)->handle($customer, 'klucz-koszyk-001', '609 808 707', livingNoticeAccepted: true);
    $order = $orders[0];

    expect(DatabaseNotification::query()->where('notifiable_id', $owner->id)->count())->toBe(1)
        ->and(DatabaseNotification::query()->where('notifiable_id', $staff->id)->count())->toBe(1)
        ->and(DatabaseNotification::query()->where('notifiable_id', $suspendedStaff->id)->count())->toBe(0)
        ->and(DatabaseNotification::query()->where('notifiable_id', $otherOwner->id)->count())->toBe(0);

    $notification = DatabaseNotification::query()->where('notifiable_id', $owner->id)->firstOrFail();
    $encoded = json_encode($notification->data, JSON_THROW_ON_ERROR);

    expect($notification->type)->toBe(FilamentDatabaseNotification::class)
        ->and($notification->data['format'] ?? null)->toBe('filament')
        ->and($notification->data['body'] ?? '')->toContain((string) $order->id)
        ->and($notification->data['actions'][0]['url'] ?? '')->toContain("/panel-sklepu/{$shop->id}/zamowienia/{$order->id}")
        ->and($encoded)->not->toContain('TajnyNickKlienta')
        ->and($encoded)->not->toContain('tajny.klient@example.test')
        ->and($encoded)->not->toContain('609 808 707');
});

it('sends filament database notification to active admins on shop application submission', function () {
    $activeAdmin = User::factory()->admin()->create();
    $suspendedAdmin = User::factory()->admin()->create(['suspended_at' => now()]);
    $aquarist = User::factory()->create();

    app(RegisterAccount::class)->handle(new RegisterAccountData(
        type: AccountType::Shop,
        name: 'Właściciel Sklepu',
        email: 'nowy.sklep@example.test',
        password: 'HasloBezpieczne123!',
        companyName: 'Rafa Sp. z o.o.',
        nip: '5260250274',
        address: 'ul. Morska 12, Gdańsk',
        phone: '500111222',
    ));

    expect(DatabaseNotification::query()->where('notifiable_id', $activeAdmin->id)->count())->toBe(1)
        ->and(DatabaseNotification::query()->where('notifiable_id', $suspendedAdmin->id)->count())->toBe(0)
        ->and(DatabaseNotification::query()->where('notifiable_id', $aquarist->id)->count())->toBe(0);

    $notification = DatabaseNotification::query()->where('notifiable_id', $activeAdmin->id)->firstOrFail();

    expect($notification->type)->toBe(FilamentDatabaseNotification::class)
        ->and($notification->data['format'] ?? null)->toBe('filament')
        ->and($notification->data['body'] ?? '')->toContain('Rafa Sp. z o.o.')
        ->and($notification->data['actions'][0]['url'] ?? '')->toContain('/admin/zgloszenia-sklepow');

    // Zwykła rejestracja akwarysty nie tworzy powiadomienia o zgłoszeniu sklepu.
    app(RegisterAccount::class)->handle(new RegisterAccountData(
        type: AccountType::Aquarist,
        name: 'Janek Akwarysta',
        email: 'janek.akwarysta@example.test',
        password: 'HasloBezpieczne123!',
    ));

    expect(DatabaseNotification::query()->where('notifiable_id', $activeAdmin->id)->count())->toBe(1);
});

it('sends filament database notification to active admins when a verified spec is disabled on batch activation', function () {
    app(ImportPackage::class)->handle(kbPackage());
    $admin = User::factory()->admin()->create();

    $care = Record::query()->where('area', Area::Care->value)->where('legacy_id', 'CH0089')->firstOrFail();
    $spec = app(SaveRecordSpec::class)->handle($admin, new SaveRecordSpecData(
        recordId: $care->id,
        sourceKind: SpecSourceKind::CatalogQuote,
        sourceRef: null,
        evidenceQuote: 'pozwala bezpiecznie obniżać pH',
        ean: null,
        attributes: ['parameter' => 'ph', 'direction' => 'down'],
    ));
    app(VerifyRecordSpec::class)->handle($admin, $spec);

    $dir = kbPackage();
    $path = $dir.DIRECTORY_SEPARATOR.'baza_pielegnacja_end1.txt.php';
    file_put_contents($path, str_replace('pozwala bezpiecznie obniżać pH', 'zmieniony opis preparatu', (string) file_get_contents($path)));

    app(ImportPackage::class)->handle($dir, $admin);

    expect($spec->refresh()->status)->toBe(RecordSpecStatus::Disabled);

    $notification = DatabaseNotification::query()->where('notifiable_id', $admin->id)->first();

    expect($notification)->not->toBeNull()
        ->and($notification->type)->toBe(FilamentDatabaseNotification::class)
        ->and($notification->data['format'] ?? null)->toBe('filament')
        ->and($notification->data['actions'][0]['url'] ?? '')->toContain('/admin/specyfikacje');
});

it('sends filament database notification to shop members when csv offer import finishes', function () {
    Storage::fake('local');
    app(ImportPackage::class)->handle(kbPackage());

    [$shop, $owner] = openShop('5260250274', 'Sklep CSV');
    $staff = staffOf($shop, $owner);

    $batch = app(PreviewOfferImport::class)->handle($owner, $shop, "id_rekordu;cena;ilosc\nFN0001;15;2");
    app(StartOfferImport::class)->handle($owner, $shop, $batch->id, true);

    expect(DatabaseNotification::query()->where('notifiable_id', $owner->id)->count())->toBe(1)
        ->and(DatabaseNotification::query()->where('notifiable_id', $staff->id)->count())->toBe(1);

    $notification = DatabaseNotification::query()->where('notifiable_id', $owner->id)->firstOrFail();

    expect($notification->type)->toBe(FilamentDatabaseNotification::class)
        ->and($notification->data['format'] ?? null)->toBe('filament')
        ->and($notification->data['body'] ?? '')->toContain('Dodane: 1')
        ->and($notification->data['actions'][0]['url'] ?? '')->toContain("/panel-sklepu/{$shop->id}/import-ofert");
});
