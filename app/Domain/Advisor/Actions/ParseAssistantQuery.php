<?php

namespace App\Domain\Advisor\Actions;

use App\Domain\Advisor\AssistantQueryParser;
use App\Domain\Advisor\Data\AssistantQuota;
use App\Domain\Advisor\Data\ParsedAssistantQuery;
use App\Domain\Advisor\Models\AssistantDailyUsage;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Egzekwuje dzienny limit pytań Asystenta w domenie (wspólny dla strony i API v1) i parsuje zapytanie.
 * Treść pytania nigdy nie jest zapisywana w bazie danych ani w logach.
 */
class ParseAssistantQuery
{
    public function __construct(
        private AssistantQueryParser $parser,
        private Settings $settings,
        private ResolveAccess $access,
        private Accounts $accounts,
    ) {}

    public function handle(User $actor, string $rawText): ParsedAssistantQuery
    {
        $today = $this->todayLocalDate();

        DB::transaction(function () use ($actor, $today): void {
            $locked = $this->accounts->lock($actor->id) ?? $actor;

            $row = AssistantDailyUsage::query()
                ->where('user_id', $locked->id)
                ->whereDate('usage_date', $today)
                ->lockForUpdate()
                ->first();

            $used = $row !== null ? (int) $row->count : 0;

            Gate::forUser($locked)->authorize('query', [AssistantDailyUsage::class, $used]);

            if ($row === null) {
                AssistantDailyUsage::create([
                    'user_id' => $locked->id,
                    'usage_date' => $today,
                    'count' => 1,
                ]);
            } else {
                $row->forceFill(['count' => $used + 1])->save();
            }
        }, attempts: 3);

        return $this->parser->parse($rawText);
    }

    public function quotaFor(User $actor): AssistantQuota
    {
        $today = $this->todayLocalDate();
        $used = (int) (AssistantDailyUsage::query()
            ->where('user_id', $actor->id)
            ->whereDate('usage_date', $today)
            ->value('count') ?? 0);

        $limit = $this->dailyLimitFor($actor);
        $decision = $this->access->handle($actor, Feature::AssistantQuery, [
            'assistant_daily_count' => $used,
        ]);

        return new AssistantQuota(
            used: $used,
            limit: $limit,
            remaining: $limit === null ? null : max(0, $limit - $used),
            canQuery: $decision->allowed,
            message: $decision->message,
        );
    }

    private function dailyLimitFor(User $actor): ?int
    {
        if ($actor->is_admin) {
            return null;
        }

        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::AssistantDailyLimit);
        $raw = $config[$actor->tier()->value] ?? null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    private function todayLocalDate(): string
    {
        return now()->timezone((string) config('app.display_timezone', 'Europe/Warsaw'))->toDateString();
    }
}
