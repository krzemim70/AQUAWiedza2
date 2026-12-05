<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\ShopArchiveExport;
use Illuminate\Support\Facades\DB;

/** Usuwa wygasłe pliki archiwów ZIP sklepów z dysku prywatnego (`local`) oraz przeterminowane rekordy. */
class PurgeShopArchives
{
    public function __construct(private Settings $settings) {}

    public function handle(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ShopArchiveExport);
        $retentionHours = max(1, (int) ($config['retention_hours'] ?? 24));
        $now = now();
        $staleCutoff = $now->copy()->subHours($retentionHours);
        $purged = 0;

        ShopArchiveExport::query()
            ->where(static function ($query) use ($now, $staleCutoff): void {
                $query->where('expires_at', '<=', $now)
                    ->orWhere(static function ($orphan) use ($staleCutoff): void {
                        $orphan->whereNull('expires_at')->where('created_at', '<=', $staleCutoff);
                    });
            })
            ->select('id')
            ->chunkById(100, function ($archives) use ($now, $staleCutoff, &$purged): void {
                foreach ($archives as $archive) {
                    DB::transaction(function () use ($archive, $now, $staleCutoff, &$purged): void {
                        $expired = ShopArchiveExport::query()
                            ->where(static function ($query) use ($now, $staleCutoff): void {
                                $query->where('expires_at', '<=', $now)
                                    ->orWhere(static function ($orphan) use ($staleCutoff): void {
                                        $orphan->whereNull('expires_at')->where('created_at', '<=', $staleCutoff);
                                    });
                            })
                            ->lockForUpdate()
                            ->find($archive->id);

                        if ($expired === null) {
                            return;
                        }

                        $expired->deleteFile();
                        $expired->delete();
                        $purged++;
                    });
                }
            });

        return $purged;
    }
}
