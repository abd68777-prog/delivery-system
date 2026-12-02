<?php

/*
|--------------------------------------------------------------------------
| API error messages, keyed by error code
|--------------------------------------------------------------------------
|
| Rendered as { code, message } by App\Exceptions\ApiException.
| Every 409 code must have a message here.
|
*/

return [

    // 401
    'UNAUTHENTICATED' => 'انتهت الجلسة أو أنها غير صالحة. يرجى تسجيل الدخول مجدداً.',

    // 403
    'FORBIDDEN' => 'ليس لديك صلاحية لتنفيذ هذا الإجراء.',
    'ACCOUNT_NOT_AUTHORIZED' => 'هذا البريد الإلكتروني غير مسجّل في النظام. تواصل مع المدير لإضافتك.',
    'ACCOUNT_INACTIVE' => 'تم إيقاف حسابك. تواصل مع المدير.',

    // 404
    'NOT_FOUND' => 'العنصر المطلوب غير موجود.',

    // 409
    'CANNOT_MODIFY_SELF' => 'لا يمكنك تغيير دورك أو إيقاف حسابك بنفسك.',

];
