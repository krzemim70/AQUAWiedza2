<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Notifications\Actions\GetNotificationSettings;
use App\Domain\Notifications\Actions\UpdateNotificationSettings;
use App\Domain\Notifications\Data\NotificationSettingsData;
use App\Http\Api\MobileApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class NotificationPreferencesApiController
{
    public function show(Request $request, GetNotificationSettings $getSettings): JsonResponse
    {
        $user = MobileApiContext::user($request);

        return new JsonResponse([
            'data' => $getSettings->handle($user)->toApiArray(),
        ]);
    }

    public function update(Request $request, UpdateNotificationSettings $update): JsonResponse
    {
        $user = MobileApiContext::user($request);
        $payload = $request->all();

        /** @var array<string, list<string>> $errors */
        $errors = [];

        /** @var array<string, array{email?: bool|null, push?: bool|null}> $categories */
        $categories = [];
        if (array_key_exists('categories', $payload)) {
            if (! is_array($payload['categories'])) {
                $errors['categories'][] = 'Pole kategorii musi być obiektem.';
            } else {
                foreach ($payload['categories'] as $code => $value) {
                    if (! is_string($code)) {
                        $errors['categories'][] = 'Kod kategorii musi być tekstem.';

                        continue;
                    }

                    if (is_bool($value)) {
                        $categories[$code] = ['email' => $value];

                        continue;
                    }

                    if (! is_array($value)) {
                        $errors["categories.{$code}"][] = 'Wartość kategorii musi być wartością logiczną lub obiektem kanałów.';

                        continue;
                    }

                    $entry = [];
                    if (array_key_exists('email', $value)) {
                        if (! is_bool($value['email'])) {
                            $errors["categories.{$code}.email"][] = 'Pole email musi być wartością logiczną.';
                        } else {
                            $entry['email'] = $value['email'];
                        }
                    }

                    if (array_key_exists('push', $value)) {
                        if (! is_bool($value['push'])) {
                            $errors["categories.{$code}.push"][] = 'Pole push musi być wartością logiczną.';
                        } else {
                            $entry['push'] = $value['push'];
                        }
                    }

                    $categories[$code] = $entry;
                }
            }
        }

        $hasQuietEnabled = false;
        $quietEnabled = true;
        $hasQuietStart = false;
        $quietStart = null;
        $hasQuietEnd = false;
        $quietEnd = null;

        if (array_key_exists('quiet_hours', $payload)) {
            if (! is_array($payload['quiet_hours'])) {
                $errors['quiet_hours'][] = 'Pole ciszy nocnej musi być obiektem.';
            } else {
                $quiet = $payload['quiet_hours'];

                if (array_key_exists('enabled', $quiet)) {
                    if (! is_bool($quiet['enabled'])) {
                        $errors['quiet_hours.enabled'][] = 'Pole enabled ciszy nocnej musi być wartością logiczną.';
                    } else {
                        $hasQuietEnabled = true;
                        $quietEnabled = $quiet['enabled'];
                    }
                }

                if (array_key_exists('start', $quiet)) {
                    if (! is_string($quiet['start'])) {
                        $errors['quiet_hours.start'][] = 'Podaj godzinę początku ciszy nocnej w formacie GG:MM.';
                    } else {
                        $hasQuietStart = true;
                        $quietStart = trim($quiet['start']);
                    }
                }

                if (array_key_exists('end', $quiet)) {
                    if (! is_string($quiet['end'])) {
                        $errors['quiet_hours.end'][] = 'Podaj godzinę końca ciszy nocnej w formacie GG:MM.';
                    } else {
                        $hasQuietEnd = true;
                        $quietEnd = trim($quiet['end']);
                    }
                }
            }
        }

        $hasDailyLimit = array_key_exists('daily_limit', $payload);
        $dailyLimit = null;
        if ($hasDailyLimit) {
            $rawLimit = $payload['daily_limit'];
            if ($rawLimit !== null && ! is_int($rawLimit)) {
                $errors['daily_limit'][] = 'Dzienny limit powiadomień musi być liczbą całkowitą lub wartością null.';
            } else {
                $dailyLimit = $rawLimit;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $updated = $update->handle($user, new NotificationSettingsData(
            categories: $categories,
            hasQuietHoursEnabled: $hasQuietEnabled,
            quietHoursEnabled: $quietEnabled,
            hasQuietHoursStart: $hasQuietStart,
            quietHoursStart: $quietStart,
            hasQuietHoursEnd: $hasQuietEnd,
            quietHoursEnd: $quietEnd,
            hasDailyLimit: $hasDailyLimit,
            dailyLimit: $dailyLimit,
            ip: $request->ip(),
        ));

        return new JsonResponse([
            'data' => $updated->toApiArray(),
        ]);
    }
}
