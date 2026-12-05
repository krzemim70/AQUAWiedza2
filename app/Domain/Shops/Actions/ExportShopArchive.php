<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Backoffice\ShopArchiveBuilder;
use App\Domain\Shops\Data\ShopArchiveDownloadData;
use App\Domain\Shops\Jobs\BuildShopArchive;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Models\ShopArchiveState;
use App\Domain\Shops\Notifications\ShopArchiveReadyNotice;
use App\Domain\Shops\Policies\ShopArchivePolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Zleca, buduje i udostępnia pełne archiwum danych sklepu (ZIP) na prywatnym dysku (`local`)
 * z kontrolą uprawnień (Policy), limitem częstotliwości, podpisanym linkiem wygasającym i audytem pobrań.
 */
class ExportShopArchive
{
    public function __construct(
        private ShopArchivePolicy $policy,
        private Settings $settings,
        private ShopArchiveBuilder $builder,
        private ?PanelAlerts $alerts = null,
    ) {}

    public function handle(User $actor, Shop $shop): ShopArchiveExport
    {
        $this->policy->request($actor, $shop)->authorize();

        $archive = DB::transaction(function () use ($actor, $shop): ShopArchiveExport {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->policy->request($actor, $lockedShop)->authorize();

            $activeQueued = ShopArchiveExport::query()
                ->where('shop_id', $lockedShop->id)
                ->where('state', ShopArchiveState::Queued->value)
                ->where('created_at', '>', now()->subHours(24))
                ->exists();

            if ($activeQueued) {
                throw ValidationException::withMessages([
                    'archive' => 'Generowanie archiwum danych sklepu jest już w toku. Poczekaj na zakończenie.',
                ]);
            }

            $cooldownMinutes = $this->cooldownMinutes();
            $latest = ShopArchiveExport::query()
                ->where('shop_id', $lockedShop->id)
                ->whereIn('state', [ShopArchiveState::Queued->value, ShopArchiveState::Ready->value])
                ->latest('id')
                ->first();

            if ($latest !== null) {
                $nextAllowedAt = $latest->created_at->copy()->addMinutes($cooldownMinutes);
                if ($nextAllowedAt->isFuture()) {
                    $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
                    $nextLabel = $nextAllowedAt->copy()->setTimezone($tz)->format('d.m.Y H:i');

                    throw ValidationException::withMessages([
                        'archive' => "Nowe archiwum danych można wygenerować raz na {$cooldownMinutes} min. Kolejne wygenerowanie będzie możliwe po {$nextLabel}.",
                    ]);
                }
            }

            $archive = ShopArchiveExport::create([
                'shop_id' => $lockedShop->id,
                'requested_by' => $actor->id,
                'state' => ShopArchiveState::Queued,
            ]);

            activity()
                ->causedBy($actor)
                ->performedOn($lockedShop)
                ->withProperties([
                    'archive_id' => $archive->id,
                ])
                ->log('Zlecono wygenerowanie pełnego archiwum danych sklepu (ZIP).');

            BuildShopArchive::dispatch($archive->id)->afterCommit();

            return $archive;
        });

        return $archive->fresh() ?? $archive;
    }

    public function generate(int $archiveId): void
    {
        $archive = ShopArchiveExport::query()
            ->with(['shop', 'requester'])
            ->find($archiveId);

        if ($archive === null || ! $archive->isQueued()) {
            return;
        }

        $requester = $archive->requester;
        $shop = $archive->shop;

        if ($requester === null || ! $this->policy->request($requester, $shop)->allowed()) {
            $this->fail($archiveId, 'Brak uprawnień do wygenerowania archiwum danych sklepu.');

            return;
        }

        $this->settings->forget(SettingKey::ShopArchiveExport);
        $retentionHours = $this->retentionHours();

        $built = $this->builder->build($shop, $archive->id);

        $ready = DB::transaction(function () use ($archiveId, $built, $retentionHours): ?ShopArchiveExport {
            $current = ShopArchiveExport::query()
                ->where('state', ShopArchiveState::Queued->value)
                ->lockForUpdate()
                ->find($archiveId);

            if ($current === null) {
                return null;
            }

            $readyAt = now();
            $current->forceFill([
                'state' => ShopArchiveState::Ready,
                'file_path' => $built['file_path'],
                'file_size_bytes' => $built['file_size_bytes'],
                'file_sha256' => $built['file_sha256'],
                'files_count' => $built['files_count'],
                'rows_count' => $built['rows_count'],
                'error_message' => null,
                'ready_at' => $readyAt,
                'expires_at' => $readyAt->copy()->addHours($retentionHours),
            ])->save();

            return $current->fresh(['shop', 'requester']);
        });

        if ($ready === null) {
            Storage::disk(ShopArchiveExport::DISK)->delete($built['file_path']);

            return;
        }

        $downloadUrl = $this->signedDownloadUrl($ready);
        $readyRequester = $ready->requester;

        if ($readyRequester !== null && $this->policy->download($readyRequester, $ready)->allowed()) {
            try {
                $readyRequester->notify(new ShopArchiveReadyNotice($ready));
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($downloadUrl !== null) {
            try {
                ($this->alerts ?? app(PanelAlerts::class))->shopArchiveReady(
                    $ready->shop_id,
                    $ready->id,
                    $downloadUrl,
                );
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function fail(int $archiveId, string $reason): void
    {
        DB::transaction(function () use ($archiveId, $reason): void {
            $archive = ShopArchiveExport::query()
                ->where('state', ShopArchiveState::Queued->value)
                ->lockForUpdate()
                ->find($archiveId);

            if ($archive === null) {
                return;
            }

            $archive->deleteFile();
            $archive->forceFill([
                'state' => ShopArchiveState::Failed,
                'error_message' => mb_substr($reason, 0, 255),
                'expires_at' => now()->addHours($this->retentionHours()),
            ])->save();
        });
    }

    public function prepareDownload(User $actor, Shop $shop, ShopArchiveExport $archive, ?string $ip = null): ShopArchiveDownloadData
    {
        if ($archive->shop_id !== $shop->id) {
            throw new AuthorizationException('Archiwum nie należy do tego sklepu.');
        }

        $this->policy->download($actor, $archive)->authorize();

        return DB::transaction(function () use ($actor, $shop, $archive, $ip): ShopArchiveDownloadData {
            $locked = ShopArchiveExport::query()
                ->where('shop_id', $shop->id)
                ->lockForUpdate()
                ->findOrFail($archive->id);

            if (! $locked->isDownloadable() || $locked->file_path === null || ! Storage::disk(ShopArchiveExport::DISK)->exists($locked->file_path)) {
                throw ValidationException::withMessages([
                    'archive' => 'Archiwum wygasło lub zostało już usunięte. Wygeneruj nową paczkę.',
                ]);
            }

            $now = now();
            $locked->forceFill([
                'downloaded_at' => $now,
                'downloads_count' => $locked->downloads_count + 1,
            ])->save();

            activity()
                ->causedBy($actor)
                ->performedOn($shop)
                ->withProperties([
                    'archive_id' => $locked->id,
                    'file_sha256' => $locked->file_sha256,
                    'file_size_bytes' => $locked->file_size_bytes,
                    'downloaded_at' => $now->toIso8601String(),
                    'ip' => $ip,
                ])
                ->log('Pobrano pełne archiwum danych sklepu (ZIP).');

            $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
            $dateSlug = ($locked->ready_at ?? $now)->copy()->setTimezone($tz)->format('Y-m-d');

            return new ShopArchiveDownloadData(
                archiveId: $locked->id,
                filePath: $locked->file_path,
                downloadName: sprintf('archiwum-sklepu-%d-%s.zip', $shop->id, $dateSlug),
            );
        });
    }

    public function signedDownloadUrl(ShopArchiveExport $archive): ?string
    {
        if (! $archive->isDownloadable() || $archive->expires_at === null) {
            return null;
        }

        return URL::temporarySignedRoute(
            'shop.archive.download',
            $archive->expires_at,
            [
                'shop' => $archive->shop_id,
                'archive' => $archive->id,
            ],
        );
    }

    public function nextAvailableAt(Shop $shop): ?Carbon
    {
        $latest = ShopArchiveExport::query()
            ->where('shop_id', $shop->id)
            ->whereIn('state', [ShopArchiveState::Queued->value, ShopArchiveState::Ready->value])
            ->latest('id')
            ->first();

        if ($latest === null) {
            return null;
        }

        $next = $latest->created_at->copy()->addMinutes($this->cooldownMinutes());

        return $next->isFuture() ? $next : null;
    }

    public function retentionHours(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ShopArchiveExport);

        return max(1, (int) ($config['retention_hours'] ?? 24));
    }

    public function cooldownMinutes(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ShopArchiveExport);

        return max(1, (int) ($config['cooldown_minutes'] ?? 60));
    }
}
