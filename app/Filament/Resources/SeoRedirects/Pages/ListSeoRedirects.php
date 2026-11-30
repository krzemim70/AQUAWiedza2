<?php

namespace App\Filament\Resources\SeoRedirects\Pages;

use App\Domain\Seo\Actions\SaveSeoRedirect;
use App\Domain\Seo\Data\SaveSeoRedirectData;
use App\Filament\Resources\SeoRedirects\SeoRedirectResource;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListSeoRedirects extends ListRecords
{
    protected static string $resource = SeoRedirectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Dodaj przekierowanie')
                ->authorize(fn (): bool => Gate::allows('manage-settings'))
                ->modalHeading('Dodaj przekierowanie 301')
                ->schema(SeoRedirectResource::formFields())
                ->action(fn (array $data, Action $action) => Support::run($action, function () use ($data): void {
                    app(SaveSeoRedirect::class)->handle(new SaveSeoRedirectData(
                        actor: Support::user(),
                        sourcePath: (string) ($data['source_path'] ?? ''),
                        targetPath: (string) ($data['target_path'] ?? ''),
                        active: (bool) ($data['active'] ?? true),
                        reason: is_string($data['reason'] ?? null) ? $data['reason'] : null,
                    ));
                }))
                ->successNotificationTitle('Dodano przekierowanie 301'),
        ];
    }
}
