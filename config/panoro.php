<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Project token
    |--------------------------------------------------------------------------
    |
    | The token of this app's project in Panoro (`pnr_…`). Without a token the
    | counters are still archived every night, but nothing is sent.
    |
    */

    'token' => env('PANORO_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Panoro address
    |--------------------------------------------------------------------------
    |
    | The base address of the Panoro instance, e.g. https://panoro.example
    |
    */

    'base_url' => env('PANORO_URL'),

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | Set to false to switch off both the nightly archive and the push.
    |
    */

    'enabled' => (bool) env('PANORO_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Archive time
    |--------------------------------------------------------------------------
    |
    | The time of day (HH:MM, in the app's schedule timezone) at which
    | `panoro:nightly` archives the Pan counters and pushes them.
    |
    */

    'archive_time' => env('PANORO_ARCHIVE_TIME', '04:00'),

    /*
    |--------------------------------------------------------------------------
    | Push days
    |--------------------------------------------------------------------------
    |
    | How many days back the push reaches when no range is given. Panoro
    | overwrites the days it receives, so an outage shorter than this heals
    | itself on the next run.
    |
    */

    'push_days' => (int) env('PANORO_PUSH_DAYS', 7),

];
