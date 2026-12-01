<?php

return [
    'url' => rtrim(env('PARTNER_SHARE_URL', 'https://share.pms-uvi.site'), '/'),
    'host' => env('PARTNER_SHARE_HOST', parse_url(env('PARTNER_SHARE_URL', 'https://share.pms-uvi.site'), PHP_URL_HOST)),
    'session_minutes' => 120,
];
