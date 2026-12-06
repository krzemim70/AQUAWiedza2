<?php

namespace App\Filament\Pages;

use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Settings\SettingVersion;
use App\Filament\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

class SettingsPage extends Page implements HasTable
{
    use InteractsWithTable;

    /**
     * Klucze z dawnego modelu afiliacyjnego i wyłączonych reguł (ukryte domyślnie, zachowane dla historii w setting_versions).
     *
     * @var list<string>
     */
    public const DEPRECATED_KEYS = [
        'tracking.dedup_window_seconds',
        'tracking.rate',
        'metrics.sample_time',
        'metrics.rollup_time',
        'shops.publication.thresholds',
        'shops.publication.average_rounding',
        'shops.plan.tiers',
        'shops.commission.rates',
        'shops.commission.enabled',
        'shops.offer.freshness',
        'shops.offer.link_check',
        'shops.leads.guest',
        'shops.views.retention',
        'aquarium.compat.temperament',
        'advisor.water_hints.map',
        'advisor.water_hints.tolerance',
    ];

    protected static ?string $title = 'Ustawienia';

    protected static ?string $slug = 'ustawienia';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.settings';

    public static function canAccess(): bool
    {
        return Gate::allows('manage-settings');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, ?array $filters): array => $this->rows($search, $filters))
            ->searchable()
            ->paginated(false)
            ->columns([
                TextColumn::make('group')->label('Grupa')->badge()->color('gray'),
                TextColumn::make('label')->label('Ustawienie')
                    ->wrap()
                    ->description(fn (array $record): string => self::keyDescription((string) $record['key'])),
                TextColumn::make('value')->label('Wartość')->html(),
                TextColumn::make('next')->label('Zaplanowana zmiana')->html()->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('group')
                    ->label('Grupa')
                    ->options(self::groupOptions()),
                SelectFilter::make('visibility')
                    ->label('Zakres')
                    ->options([
                        'active' => 'Tylko aktywne',
                        'all' => 'Wszystkie (z wycofanymi)',
                    ])
                    ->default('active')
                    ->selectablePlaceholder(false),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('change')
                        ->label('Zmień')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->authorize(fn () => Gate::allows('manage-settings'))
                        ->requiresConfirmation()
                        ->fillForm(fn (array $record) => [
                            'value' => self::input(app(Settings::class)->get(SettingKey::from($record['key']))),
                            'effective_from' => now(),
                        ])
                        ->schema(fn (array $record) => [
                            self::valueField(SettingKey::from($record['key'])),
                            DateTimePicker::make('effective_from')->label('Obowiązuje od')->seconds(false)->timezone((string) config('app.display_timezone'))->required(),
                            TextInput::make('reason')->label('Powód zmiany')->required()->maxLength(255),
                        ])
                        ->action(fn (array $record, array $data, Action $action) => Support::run($action, function () use ($record, $data): void {
                            $key = SettingKey::from($record['key']);
                            app(ChangeSetting::class)->handle(new ChangeSettingData(
                                Support::user(), $key, self::parse($key, $data['value']), $data['reason'], Carbon::parse($data['effective_from'], 'UTC'),
                            ));
                        }))
                        ->successNotificationTitle('Zapisano nową wersję ustawienia'),
                    Action::make('history')
                        ->label('Historia')
                        ->icon(Heroicon::OutlinedClock)
                        ->modalHeading(fn (array $record) => 'Historia: '.$record['label'])
                        ->modalContent(fn (array $record) => self::history(SettingKey::from($record['key'])))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Zamknij'),
                ])->label('Akcje'),
            ]);
    }

    /**
     * @param  array<string, mixed>|null  $filters
     * @return array<string, array<string, string>>
     */
    private function rows(?string $search = null, ?array $filters = null): array
    {
        $settings = app(Settings::class);
        $future = SettingVersion::where('effective_from', '>', now())->orderBy('effective_from')->get()->unique('key')->keyBy('key');

        $visibility = is_string($filters['visibility']['value'] ?? null) ? $filters['visibility']['value'] : 'active';
        $selectedGroup = is_string($filters['group']['value'] ?? null) && $filters['group']['value'] !== '' ? $filters['group']['value'] : null;
        $needle = mb_strtolower(trim((string) $search));

        $rows = [];
        foreach (SettingKey::cases() as $key) {
            if ($visibility !== 'all' && in_array($key->value, self::DEPRECATED_KEYS, true)) {
                continue;
            }

            if ($selectedGroup !== null && $key->group() !== $selectedGroup) {
                continue;
            }

            if ($needle !== '') {
                $haystack = mb_strtolower($key->label().' '.$key->value.' '.$key->group());
                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $next = $future->get($key->value);
            $rows[$key->value] = [
                'key' => $key->value,
                'group' => $key->group(),
                'label' => $key->label(),
                'value' => self::show($settings->get($key)),
                'next' => $next ? e($next->effective_from->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i')).self::show($next->value) : '',
            ];
        }

        return collect($rows)->sortBy('group')->all();
    }

    /** @return array<string, string> */
    private static function groupOptions(): array
    {
        $groups = [];
        foreach (SettingKey::cases() as $key) {
            $group = $key->group();
            $groups[$group] = $group;
        }
        asort($groups);

        return $groups;
    }

    private static function keyDescription(string $rawKey): string
    {
        $base = SettingKey::from($rawKey)->description() ?? $rawKey;

        return in_array($rawKey, self::DEPRECATED_KEYS, true) ? $base.' (wycofane)' : $base;
    }

    private static function show(mixed $value): string
    {
        return '<pre class="max-w-xs sm:max-w-md overflow-x-auto text-xs whitespace-pre-wrap">'.e(is_bool($value)
            ? ($value ? 'tak' : 'nie')
            : (is_scalar($value) ? (string) $value : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))).'</pre>';
    }

    private static function input(mixed $value): mixed
    {
        return is_array($value) ? json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : $value;
    }

    private static function valueField(SettingKey $key): Textarea|Toggle|TextInput
    {
        $default = $key->default();
        $field = match (true) {
            is_bool($default) => Toggle::make('value'),
            is_array($default) => Textarea::make('value')->rows(10)->helperText('JSON'),
            is_int($default) || is_float($default) || $default === null => TextInput::make('value')->numeric(),
            default => TextInput::make('value'),
        };

        return $field->label('Wartość')->required(! is_bool($default) && $default !== null);
    }

    private static function parse(SettingKey $key, mixed $input): mixed
    {
        $default = $key->default();

        return match (true) {
            is_array($default) => json_decode((string) $input, true),
            is_int($default) || is_float($default) || $default === null => is_numeric($input) ? $input + 0 : ($input === '' ? null : $input),
            default => $input,
        };
    }

    private static function history(SettingKey $key): HtmlString
    {
        $rows = SettingVersion::with('author')->where('key', $key->value)->orderByDesc('effective_from')->get()
            ->map(fn (SettingVersion $v) => '<tr><td>'.e($v->effective_from->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i')).'</td><td>'
                .e($v->author->name ?? 'brak danych').'</td><td>'.e($v->reason).'</td><td>'.self::show($v->value).'</td></tr>')
            ->implode('');

        return new HtmlString($rows === ''
            ? '<p>Brak zmian, obowiązuje wartość domyślna.</p>'
            : '<div class="overflow-x-auto"><table class="w-full text-sm"><tr><th>Od</th><th>Autor</th><th>Powód</th><th>Wartość</th></tr>'.$rows.'</table></div>');
    }
}
