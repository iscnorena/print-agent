<?php

/*
| Animated logos. A worker outside this project asks for them over HTTP and returns the videos.
*/

return [

    /*
    | SHA-256 of the worker's token: "php artisan logo:token" makes both. Empty: its routes answer 401.
    */
    'token_hash' => env('LOGOS_TOKEN_HASH'),

    /*
    | Subdomain of the business whose Telegram gets the worker's own notices.
    */
    'business' => env('LOGOS_BUSINESS', 'gabbana'),

    /*
    | Phones (10 digits, separated by commas) that see "Animar mi logo" where it is still off.
    */
    'pilot_phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOGOS_PILOT_PHONES', ''))))),

];
