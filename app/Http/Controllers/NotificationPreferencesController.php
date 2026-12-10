<?php

namespace App\Http\Controllers;

use App\Domain\Notifications\Actions\GetNotificationSettings;
use App\Domain\Notifications\Actions\UnsubscribeNotificationTopic;
use App\Domain\Notifications\Actions\UpdateNotificationSettings;
use App\Domain\Notifications\Data\NotificationSettingsData;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\Topic;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Zarządzanie preferencjami powiadomień w Moim koncie, zgoda w kontekście oraz jednoklikowe wypisanie podpisanym linkiem. */
class NotificationPreferencesController
{
    public function show(Request $request, GetNotificationSettings $getSettings): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return view('notifications.settings', [
            'settings' => $getSettings->handle($user),
            'canManageNotifications' => Gate::forUser($user)->allows('update', [NotificationUserSetting::class, $user]),
        ]);
    }

    public function update(Request $request, UpdateNotificationSettings $update): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $request->validate([
            'daily_limit' => ['nullable', 'integer', 'min:0'],
        ], [
            'daily_limit.integer' => 'Dzienny limit powiadomień musi być liczbą całkowitą.',
            'daily_limit.min' => 'Dzienny limit powiadomień nie może być ujemny.',
        ]);

        /** @var array<string, mixed> $rawCategories */
        $rawCategories = is_array($request->input('categories')) ? $request->input('categories') : [];
        $categories = [];

        foreach (Topic::manageable() as $topic) {
            if ($topic->isTransactional()) {
                continue;
            }

            if (array_key_exists($topic->value, $rawCategories)) {
                $categories[$topic->value] = [
                    'email' => filter_var($rawCategories[$topic->value], FILTER_VALIDATE_BOOLEAN),
                ];
            }
        }

        $dailyLimitRaw = $request->input('daily_limit');
        $dailyLimit = is_numeric($dailyLimitRaw) ? (int) $dailyLimitRaw : null;

        $update->handle($user, new NotificationSettingsData(
            categories: $categories,
            hasQuietHoursEnabled: $request->has('quiet_hours_enabled'),
            quietHoursEnabled: $request->boolean('quiet_hours_enabled'),
            hasQuietHoursStart: $request->filled('quiet_hours_start'),
            quietHoursStart: is_string($request->input('quiet_hours_start')) ? trim((string) $request->input('quiet_hours_start')) : null,
            hasQuietHoursEnd: $request->filled('quiet_hours_end'),
            quietHoursEnd: is_string($request->input('quiet_hours_end')) ? trim((string) $request->input('quiet_hours_end')) : null,
            hasDailyLimit: $request->has('daily_limit'),
            dailyLimit: $dailyLimit,
            ip: $request->ip(),
        ));

        $redirectTo = $request->input('redirect_to') === 'account'
            ? route('account').'#powiadomienia'
            : route('account.notifications');

        return redirect()->to($redirectTo)->with('status', 'Zapisano ustawienia powiadomień.');
    }

    public function decideContextual(Request $request, UpdateNotificationSettings $update): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $allowedTopics = array_map(static fn (Topic $topic): string => $topic->value, Topic::contextualTopics());

        /** @var array{topic: string, allow: bool|int|string, return_to?: string|null} $validated */
        $validated = $request->validate([
            'topic' => ['required', 'string', 'in:'.implode(',', $allowedTopics)],
            'allow' => ['required', 'boolean'],
            'return_to' => ['nullable', 'string', 'max:500'],
        ]);

        $topic = Topic::from($validated['topic']);
        $allow = $request->boolean('allow');

        $update->handle($user, new NotificationSettingsData(
            categories: [$topic->value => ['email' => $allow]],
            ip: $request->ip(),
        ));

        $message = $allow
            ? 'Zapisano: włączono powiadomienia e-mail dla kategorii „'.$topic->label().'”.'
            : 'Zapisano: wyłączono powiadomienia e-mail dla kategorii „'.$topic->label().'”. Możesz to zmienić w Moim koncie.';

        $returnTo = self::safeReturnTo($validated['return_to'] ?? null);

        return ($returnTo !== null ? redirect()->to($returnTo) : back())
            ->with('notification_consent_status', $message);
    }

    public function unsubscribe(
        Request $request,
        int $user,
        string $topic,
        UnsubscribeNotificationTopic $unsubscribe,
    ): Response {
        $resolvedTopic = Topic::tryFrom($topic);
        abort_if($resolvedTopic === null || $resolvedTopic->isTransactional(), 404);

        // GET (np. skaner linków w poczcie) tylko pokazuje potwierdzenie; wypisanie wykonuje POST z CSRF.
        $confirm = $request->isMethod('GET');
        $updated = $confirm ? false : $unsubscribe->handle($user, $resolvedTopic, $request->ip());

        return response()->view('notifications.unsubscribe', [
            'confirmUrl' => $confirm ? $request->fullUrl() : null,
            'updated' => $updated,
            'topicLabel' => $resolvedTopic->label(),
        ])->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex');
    }

    private static function safeReturnTo(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || ! str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return null;
        }

        return $trimmed;
    }
}
