<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\PublishShopTermsData;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\Notifications\ShopTermsChangedNotice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Publikuje nową wersję Regulaminu dla Sklepów z zachowaniem wyprzedzenia P2B (art. 3 ust. 2 UE 2019/1150). */
class PublishShopTermsVersion
{
    public function __construct(private Settings $settings) {}

    public function handle(User $admin, PublishShopTermsData $data): ShopTermsVersion
    {
        Gate::forUser($admin)->authorize('manage-settings');

        Validator::make(
            [
                'version' => $data->version,
                'title' => trim($data->title),
                'summary' => trim($data->summary),
                'body' => trim($data->body),
                'effective_from' => $data->effectiveFrom,
            ],
            [
                'version' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9._-]{1,16}$/', Rule::unique('shop_terms_versions', 'version')],
                'title' => ['required', 'string', 'max:255'],
                'summary' => ['required', 'string', 'min:5', 'max:2000'],
                'body' => ['required', 'string', 'min:20'],
                'effective_from' => ['required'],
            ],
        )->validate();

        return DB::transaction(function () use ($admin, $data): ShopTermsVersion {
            $hasExisting = ShopTermsVersion::query()->lockForUpdate()->exists();

            if (! $hasExisting) {
                if ($data->effectiveFrom->lt(now()->subMinute())) {
                    throw ValidationException::withMessages([
                        'effective_from' => 'Data wejścia w życie pierwszej wersji nie może być w przeszłości.',
                    ]);
                }
            } else {
                $minDays = (int) $this->settings->get(SettingKey::ShopTermsNoticeDays);
                if ($data->effectiveFrom->lt(now()->addDays($minDays)->startOfMinute())) {
                    throw ValidationException::withMessages([
                        'effective_from' => "Kolejna wersja regulaminu dla sklepów musi wchodzić w życie z wyprzedzeniem co najmniej {$minDays} dni.",
                    ]);
                }
            }

            $version = ShopTermsVersion::create([
                'version' => $data->version,
                'title' => trim($data->title),
                'summary' => trim($data->summary),
                'body' => trim($data->body),
                'effective_from' => $data->effectiveFrom,
                'published_by' => $admin->id,
            ]);

            activity()
                ->causedBy($admin)
                ->performedOn($version)
                ->withProperties([
                    'version' => $version->version,
                    'effective_from' => $version->effective_from->toIso8601String(),
                ])
                ->log('shop terms published');

            if ($hasExisting) {
                DB::afterCommit(function () use ($version): void {
                    $owners = User::query()
                        ->whereIn('id', Member::query()
                            ->select('user_id')
                            ->where('role', MemberRole::Owner->value)
                            ->whereHas('shop', fn ($q) => $q->whereIn('state', [
                                ShopState::Preparation->value,
                                ShopState::Active->value,
                                ShopState::Suspended->value,
                            ])))
                        ->get();

                    if ($owners->isNotEmpty()) {
                        Notification::send($owners, new ShopTermsChangedNotice($version));
                        $version->forceFill(['notified_at' => now()])->save();
                    }
                });
            }

            return $version;
        });
    }
}
