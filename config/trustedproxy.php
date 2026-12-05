<?php

$proxies = env('TRUSTED_PROXIES');

return [
    'proxies' => is_string($proxies) && trim($proxies) !== '' ? trim($proxies) : null,
];
