<?php

/*
|--------------------------------------------------------------------------
| Default operational settings (SRS §4.7)
|--------------------------------------------------------------------------
|
| Seeded into the `settings` table once; after that the admin changes them
| from the settings screen without any technical help. Changing a value here
| does NOT overwrite a value that is already in the database.
|
| All amounts are whole new Syrian pounds.
|
*/

return [

    'defaults' => [
        // From the client (SRS §8): empty until they send them.
        'office_name' => null,
        'office_phone' => null,
        'office_logo_path' => null,

        // Temporary until the client confirms it (the SRS accounting example uses 150).
        'default_fee' => 150,

        'default_office_share' => 0,
        // 'fixed' (default_office_share) or 'percent' (office_share_percent of the fee).
        'office_share_mode' => 'fixed',
        'office_share_percent' => 10, // allowed 0-100
        'max_open_orders_per_captain' => 2, // allowed 1-5
        'work_day_start' => '06:00',
        'invoice_show_old_currency' => false,
        'alert_sound_enabled' => true,
        'waiting_alert_minutes' => 10,
        'late_alert_minutes' => 60,
    ],

];
