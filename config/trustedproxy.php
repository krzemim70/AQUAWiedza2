<?php

$proxies = env('TRUSTED_PROXIES');

if (is_string($proxies)) {
    $trimmed = trim($proxies);
    if ($trimmed === '') {
        $parsed = null;
    } elseif ($trimmed === '*' || $trimmed === '**') {
        $parsed = $trimmed;
    } else {
        $list = array_values(array_filter(
            array_map('trim', explode(',', $trimmed)),
            static fn (string $ip): bool => $ip !== '',
        ));
        $parsed = $list !== [] ? $list : null;
    }
} else {
    $parsed = null;
}

return [
    'proxies' => $parsed,
];
