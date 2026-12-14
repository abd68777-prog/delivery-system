<?php

// The services checked by GET /api/v1/health (App\Services\SystemHealth),
// named in the SERVICE_UNAVAILABLE message.
return [
    'database' => 'قاعدة البيانات',
    'cache' => 'الكاش',
    'queue' => 'طابور المهام',
    'separator' => '، ',
];
