<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\SaveShopCompanyProfile;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\ShopSlug;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Dane firmy, kontakt dla kupujących oraz oświadczenia właściciela sklepu.
 *
 * @property-read Schema $form
 */
class CompanyProfile extends Page
{
    protected static ?string $title = 'Dane firmy i oświadczenia';

    protected static ?string $navigationLabel = 'Dane firmy i oświadczenia';

    protected static ?string $slug = 'dane-firmy';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.shop.pages.company-profile';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return app(Access::class)->isOwner(Support::user(), Support::shop()->id);
    }

    public function mount(): void
    {
        $this->fillFromShop(Support::shop());
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Dane podmiotu')
                ->description('Zmiana nazwy firmy lub numeru NIP wymaga kontaktu z administratorem. Profil można rozszerzyć na „Sklep i usługodawca” bez ponownej weryfikacji NIP.')
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label('Nazwa firmy')->disabled()->dehydrated(false),
                    TextInput::make('nip')->label('NIP')->disabled()->dehydrated(false),
                    TextInput::make('slug')
                        ->label('Adres strony sklepu (slug)')
                        ->prefix('/sklepy/')
                        ->required()
                        ->minLength(2)
                        ->maxLength(ShopSlug::MAX_LENGTH)
                        ->regex(ShopSlug::FORMAT_REGEX)
                        ->rule('not_regex:'.ShopSlug::NON_NUMERIC_REGEX)
                        ->helperText('Małe litery a-z, cyfry i myślniki (nie same cyfry). Adres publicznej strony sklepu.')
                        ->validationMessages([
                            'regex' => 'Adres strony sklepu (slug) może zawierać wyłącznie małe litery a-z, cyfry i myślniki.',
                            'not_regex' => 'Adres strony sklepu (slug) nie może składać się wyłącznie z cyfr.',
                        ])
                        ->columnSpanFull(),
                    Select::make('profile_type')
                        ->label('Profil działalności')
                        ->options(fn (): array => self::availableProfileOptions(Support::shop()))
                        ->disabled(fn (): bool => Support::shop()->profile_type === ShopProfile::Both)
                        ->dehydrated(true)
                        ->required()
                        ->live()
                        ->helperText(fn (): string => match (Support::shop()->profile_type) {
                            ShopProfile::Shop => 'Możesz rozszerzyć profil na „Sklep i usługodawca”, aby dodawać także oferty usług.',
                            ShopProfile::ServiceProvider => 'Możesz rozszerzyć profil na „Sklep i usługodawca”, aby sprzedawać także produkty (wymaga oświadczenia o gatunkach zakazanych).',
                            ShopProfile::Both => 'Profil obejmuje sprzedaż produktów oraz oferty usług.',
                        })
                        ->columnSpanFull(),
                ]),
            Section::make('Siedziba i kontakt dla kupujących')
                ->description('Dane wyświetlane przy ofertach i w koszyku zgodnie z obowiązkami informacyjnymi sprzedawcy.')
                ->schema([
                    TextInput::make('address')->label('Adres siedziby')->required()->maxLength(255),
                    TextInput::make('contact_email')->label('E-mail kontaktowy')->email()->required()->maxLength(254),
                    TextInput::make('contact_phone')->label('Telefon kontaktowy')->tel()->required()->maxLength(32)
                        ->rule('regex:/^[0-9 +()-]{7,32}$/')
                        ->validationMessages(['regex' => 'Podaj numer telefonu (cyfry, spacje, + i -).']),
                ]),
            Section::make('Zasady zwrotów')
                ->description('Wyświetlane kupującym przy ofertach i na stronie sklepu. Dostosuj wzór do zasad swojego sklepu, w tym dla zwierząt żywych.')
                ->schema([
                    Textarea::make('return_policy')
                        ->label('Zasady zwrotów i odstąpienia od umowy')
                        ->rows(6)
                        ->maxLength(4000)
                        ->helperText('Domyślny wzór możesz dowolnie edytować. Pozostawienie pustego pola wyświetli przy ofercie komunikat „Sklep nie podał zasad zwrotów” z linkiem do regulaminu serwisu.'),
                ]),
            Section::make('Oświadczenia i regulamin')
                ->schema([
                    Checkbox::make('declare_prohibited_species')
                        ->label('Oświadczam, że prowadzę działalność gospodarczą pod podanym numerem NIP i zobowiązuję się nie wystawiać w serwisie gatunków zakazanych (w tym inwazyjnych gatunków obcych IGO oraz gatunków chronionych bez wymaganych zezwoleń).')
                        ->visible(fn (Get $get): bool => self::profileRequiresDeclaration($get('profile_type')))
                        ->accepted(fn (Get $get): bool => self::profileRequiresDeclaration($get('profile_type')))
                        ->validationMessages(['accepted' => 'Wymagane jest potwierdzenie oświadczenia o gatunkach zakazanych.'])
                        ->helperText(function (): string {
                            $declaredAt = Support::shop()->prohibited_species_declared_at;
                            if ($declaredAt === null) {
                                return 'Wymagane potwierdzenie dla sprzedaży produktów.';
                            }

                            return 'Złożono: '.$declaredAt->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i');
                        }),
                    Checkbox::make('accept_shop_terms')
                        ->label(function (): HtmlString|string {
                            $current = ShopTermsVersion::currentAt();
                            if ($current === null) {
                                return 'Akceptuję Regulamin dla Sklepów';
                            }

                            return new HtmlString('Akceptuję aktualny <a href="'.e(route('shops.terms.show')).'" target="_blank" rel="noopener" class="underline">Regulamin dla Sklepów</a> (wersja '.e($current->version).')');
                        })
                        ->visible(fn (): bool => ShopTermsVersion::currentAt() !== null)
                        ->helperText(function (): ?string {
                            $current = ShopTermsVersion::currentAt();
                            if ($current === null) {
                                return null;
                            }

                            $shop = Support::shop();
                            if ($shop->shop_terms_version === $current->version && $shop->shop_terms_accepted_at !== null) {
                                return 'Zaakceptowano wersję '.$shop->shop_terms_version.' ('.$shop->shop_terms_accepted_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i').').';
                            }

                            return 'Wymagana akceptacja obowiązującej wersji '.$current->version.'.';
                        }),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('Zapisz dane firmy')
                            ->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        try {
            $rawProfile = $data['profile_type'] ?? null;
            $profileType = $rawProfile instanceof ShopProfile
                ? $rawProfile
                : (is_string($rawProfile) ? ShopProfile::tryFrom($rawProfile) : null);

            $shop = app(SaveShopCompanyProfile::class)->handle(
                Support::user(),
                Support::shop(),
                new ShopCompanyProfileData(
                    address: (string) ($data['address'] ?? ''),
                    contactEmail: (string) ($data['contact_email'] ?? ''),
                    contactPhone: (string) ($data['contact_phone'] ?? ''),
                    declareProhibitedSpecies: (bool) ($data['declare_prohibited_species'] ?? false),
                    acceptShopTerms: (bool) ($data['accept_shop_terms'] ?? false),
                    profileType: $profileType ?? Support::shop()->profile_type,
                    slug: is_string($data['slug'] ?? null) ? $data['slug'] : null,
                    returnPolicy: is_string($data['return_policy'] ?? null) ? $data['return_policy'] : null,
                    updateReturnPolicy: true,
                ),
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError("data.{$key}", implode(' ', $messages));
            }

            return;
        } catch (AuthorizationException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $this->fillFromShop($shop, useReturnPolicyDefault: false);

        Notification::make()
            ->title('Zapisano dane firmy i oświadczenia.')
            ->success()
            ->send();
    }

    private function fillFromShop(Shop $shop, bool $useReturnPolicyDefault = true): void
    {
        $currentTerms = ShopTermsVersion::currentAt();

        $this->form->fill([
            'name' => $shop->name,
            'nip' => $shop->nip,
            'slug' => $shop->slug,
            'profile_type' => $shop->profile_type->value,
            'address' => $shop->address ?? '',
            'contact_email' => $shop->contact_email ?? '',
            'contact_phone' => $shop->contact_phone ?? '',
            'return_policy' => $shop->return_policy ?? ($useReturnPolicyDefault ? Shop::DEFAULT_RETURN_POLICY : ''),
            'declare_prohibited_species' => $shop->prohibited_species_declared_at !== null,
            'accept_shop_terms' => $currentTerms !== null
                && $shop->shop_terms_version === $currentTerms->version
                && $shop->shop_terms_accepted_at !== null,
        ]);
    }

    /** @return array<string, string> */
    private static function availableProfileOptions(Shop $shop): array
    {
        if ($shop->profile_type === ShopProfile::Both) {
            return [
                ShopProfile::Both->value => ShopProfile::Both->label(),
            ];
        }

        return [
            $shop->profile_type->value => $shop->profile_type->label(),
            ShopProfile::Both->value => ShopProfile::Both->label(),
        ];
    }

    private static function profileRequiresDeclaration(mixed $rawProfile): bool
    {
        $profile = $rawProfile instanceof ShopProfile
            ? $rawProfile
            : (is_string($rawProfile) ? ShopProfile::tryFrom($rawProfile) : null);

        return ($profile ?? Support::shop()->profile_type)->requiresProhibitedSpeciesDeclaration();
    }
}
