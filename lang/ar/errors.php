<?php

/*
|--------------------------------------------------------------------------
| API error messages, keyed by error code (App\Enums\ErrorCode)
|--------------------------------------------------------------------------
|
| Each message says the reason and what to do (SRS §5.2).
| Placeholders (:name) are filled by the code that throws the error.
|
*/

return [

    // Generic
    'VALIDATION_FAILED' => 'تحقق من الحقول المعلَّمة.',
    'UNAUTHENTICATED' => 'انتهت الجلسة، سجّل الدخول من جديد.',
    'FORBIDDEN' => 'هذا الإجراء للمدير فقط.',
    'NOT_FOUND' => 'العنصر المطلوب غير موجود، تأكد من الرابط أو حدّث الصفحة.',
    'METHOD_NOT_ALLOWED' => 'هذا الإجراء غير مدعوم على هذا العنوان.',
    'TOO_MANY_REQUESTS' => 'طلبات كثيرة خلال وقت قصير، انتظر قليلًا ثم حاول مجددًا.',
    'SERVER_ERROR' => 'تعذّر تنفيذ العملية على الخادم، حاول مجددًا وإن تكرر ذلك أبلغ المدير.',
    'SERVICE_UNAVAILABLE' => 'الخادم يعمل لكن هذه الخدمات لا تستجيب: :services. أبلغ مسؤول السيرفر.',

    // Accounts
    'ACCOUNT_NOT_AUTHORIZED' => 'هذا البريد الإلكتروني غير مضاف إلى النظام، راجع المدير لإضافتك.',
    'ACCOUNT_INACTIVE' => 'هذا الحساب موقوف، راجع المدير.',
    'LAST_ACTIVE_ADMIN' => 'لا يمكن إيقاف آخر حساب مدير فعّال أو تغيير دوره.',
    'SELF_DEACTIVATION' => 'لا يمكنك إيقاف حسابك بنفسك.',

    // Customers
    'CUSTOMER_NOT_FOUND' => 'لا يوجد زبون بهذا الرقم، أدخل اسمه لإضافته.',
    'MOBILE_TAKEN' => 'هذا الرقم مسجّل للزبون «:name».',

    // Captains
    'CAPTAIN_LIMIT_REACHED' => 'الكابتن وصل للحد، اختر غيره.',
    'CAPTAIN_BUSY_CONFIRM_REQUIRED' => 'معه طلب إلى :address، إضافة طلب ثانٍ؟',
    'CAPTAIN_ABSENT' => 'الكابتن مسجّل غائبًا اليوم، اختر غيره.',
    'CAPTAIN_INACTIVE' => 'الكابتن موقوف، اختر غيره.',
    'CAPTAIN_HAS_OPEN_ORDER' => 'معه طلب مفتوح، أغلقه أو انقله أولًا.',
    'CAPTAIN_ALREADY_ABSENT' => 'الكابتن مسجّل غائبًا اليوم.',
    'CAPTAIN_NOT_ABSENT' => 'الكابتن غير مسجّل غائبًا اليوم.',
    'CAPTAIN_MOBILE_TAKEN' => 'هذا الرقم مسجّل للكابتن «:name».',

    // Orders
    'INVALID_TRANSITION' => 'لا يمكن تنفيذ هذا الإجراء: الطلب بحالة «:status».',
    'ORDER_FINAL' => 'الطلب في حالة نهائية ولا يُعدَّل.',
    'ORDER_LOCKED' => 'الطلب محسوب في دفعة مقبوضة ولا يُعدَّل ولا يُعاد فتحه.',
    'STALE_ORDER' => 'عُدّل الطلب من جهاز آخر، حدّث الصفحة ثم أعد المحاولة.',
    'ORDER_HAS_NO_CAPTAIN' => 'أسند كابتنًا للطلب قبل طباعة فاتورته.',
    'SHARE_GREATER_THAN_FEE' => 'حصة المكتب أكبر من الأجرة.',
    'CANCEL_REASON_INACTIVE' => 'سبب الإلغاء هذا معطَّل، اختر سببًا آخر.',

    // Accounting
    'PAYMENT_EXCEEDS_BALANCE' => 'المبلغ أكبر من الرصيد المتبقي (:balance ل.س).',
    'NO_PAYMENT_TO_CANCEL' => 'لا توجد دفعة فعّالة لهذا الكابتن.',
    'PAYMENT_NOT_LAST' => 'يمكن إلغاء آخر دفعة فعّالة للكابتن فقط، حدّث الصفحة لترى آخر دفعة.',

];
