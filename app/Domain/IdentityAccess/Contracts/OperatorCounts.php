<?php

namespace App\Domain\IdentityAccess\Contracts;

use App\Domain\IdentityAccess\Data\IdentityOperatorCounts;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Odczyt liczników modułu kont i zgłoszeń sklepów dla pulpitu operatora. */
class OperatorCounts
{
    public function pendingShopApplications(): int
    {
        return ShopApplication::query()
            ->where('status', ShopApplication::PENDING)
            ->count();
    }

    public function summary(int $days = 30): IdentityOperatorCounts
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $now = now();

        $activeBase = User::query()
            ->whereNull('suspended_at')
            ->whereNotNull('email_verified_at');

        $activeAccounts = (clone $activeBase)->count();
        $fishroomAccounts = (clone $activeBase)->where('fishroom_ends_at', '>', $now)->count();
        $tankAccounts = max(0, $activeAccounts - $fishroomAccounts);

        return new IdentityOperatorCounts(
            pendingShopApplications: $this->pendingShopApplications(),
            activeAccounts: $activeAccounts,
            tankAccounts: $tankAccounts,
            fishroomAccounts: $fishroomAccounts,
            dailyRegistrations: $this->dailySeries(User::query(), 'created_at', $days),
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array<string, int>
     */
    private function dailySeries(Builder $query, string $column, int $days): array
    {
        $tz = (string) config('app.display_timezone');
        $endLocal = now()->timezone($tz)->endOfDay();
        $startLocal = now()->timezone($tz)->subDays($days - 1)->startOfDay();

        $series = [];
        for ($day = $startLocal->copy(); $day->lte($endLocal); $day->addDay()) {
            $series[$day->toDateString()] = 0;
        }

        $rows = $query
            ->whereNotNull($column)
            ->whereBetween($column, [$startLocal->copy()->utc(), $endLocal->copy()->utc()])
            ->selectRaw("DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00') as bucket, COUNT(*) as aggregate")
            ->groupBy('bucket')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            /** @var object{bucket: string, aggregate: int|string} $row */
            $localDate = Carbon::parse((string) $row->bucket, 'UTC')->timezone($tz)->toDateString();
            if (array_key_exists($localDate, $series)) {
                $series[$localDate] += (int) $row->aggregate;
            }
        }

        return $series;
    }
}
