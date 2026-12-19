<?php

// Telegram alerts for the server admin (App\Services\TelegramAlert). The
// project name is put before each one.
return [
    'job_failed' => "⚠️ فشلت مهمة بالخلفية: :job (طابور :queue)\nالسبب: :reason\nالوقت: :time\nالمهام المتكررة من نفس النوع لا تُرسل قبل :minutes دقائق. التفاصيل في Sentry وسجل Laravel.",
    'workers_stopped' => "🔴 طابور :queue متوقف: لم يشتغل عليه أي worker منذ 5 دقائق، فالمهام (ومنها التحديث اللحظي) لا تُنفَّذ.\nتحقق من حاويتي queue وrealtime: docker compose -f docker-compose.prod.yml ps\nيتكرر التنبيه كل ساعة حتى يعود.",
    'workers_back' => '🟢 طابور :queue عاد يعمل.',
];
