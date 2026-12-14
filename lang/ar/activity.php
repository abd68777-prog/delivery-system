<?php

/*
 * Arabic names of the fields kept in the activity log (before / after),
 * sent with each change as "label" (GET /activity-logs).
 *
 * Every key the code logs must have a name here: the test suite fails on
 * a logged key without one (tests/TestCase.php).
 */
return [
    'fields' => [
        // Orders
        'id' => 'المعرّف',
        'number' => 'رقم الطلب',
        'client_uuid' => 'معرّف النموذج',
        'status' => 'الحالة',
        'customer_id' => 'الزبون',
        'customer_name' => 'اسم الزبون',
        'customer_mobile' => 'موبايل الزبون',
        'address_id' => 'العنوان',
        'address_text' => 'نص العنوان',
        'area_id' => 'المنطقة',
        'body' => 'نص الطلب',
        'notes' => 'الملاحظات',
        'fee' => 'الأجرة',
        'fee_modified' => 'الأجرة معدّلة',
        'office_share' => 'حصة المكتب',
        'share_modified' => 'الحصة معدّلة',
        'share_percent' => 'نسبة حصة المكتب',
        'is_modified' => 'معدّل',
        'captain_id' => 'الكابتن',
        'delivery_method' => 'طريقة تسليم الفاتورة',
        'assigned_at' => 'وقت الإسناد',
        'queued_at' => 'وقت النزول للانتظار',
        'closed_at' => 'وقت الإغلاق',
        'cancel_reason_id' => 'سبب الإلغاء',
        'cancel_note' => 'ملاحظة الإلغاء',
        'created_by' => 'أنشأه',
        'locked_by_payment_id' => 'الدفعة التي أقفلته',

        // Prints
        'print_id' => 'الطباعة',
        'type' => 'نوع النسخة',
        'is_duplicate' => 'نسخة مكررة',

        // Customers, addresses, captains, users
        'name' => 'الاسم',
        'mobile' => 'رقم الموبايل',
        'label' => 'التسمية',
        'text' => 'النص',
        'is_hidden' => 'مخفي',
        'last_used_at' => 'آخر استخدام',
        'is_active' => 'فعّال',
        'last_freed_at' => 'آخر تحرّر',
        'user_id' => 'المستخدم',
        'email' => 'البريد الإلكتروني',
        'role' => 'الدور',
        'clerk_id' => 'حساب Clerk',

        // Absences
        'work_day' => 'يوم العمل',
        'note' => 'الملاحظة',
        'recorded_by' => 'سجّله',
        'returned_at' => 'وقت العودة',

        // Payments
        'amount' => 'المبلغ',
        'balance_before' => 'الرصيد قبل الدفعة',
        'locked_orders_count' => 'عدد الطلبات المقفلة',
        'unlocked_orders_count' => 'عدد الطلبات المفتوحة من جديد',
        'received_by' => 'استلمها',
        'is_cancelled' => 'ملغاة',
        'cancel_reason' => 'سبب الإلغاء',
        'cancelled_by' => 'ألغاها',
        'cancelled_at' => 'وقت الإلغاء',

        // Settings
        'office_name' => 'اسم المكتب',
        'office_phone' => 'هاتف المكتب',
        'office_logo_path' => 'شعار المكتب',
        'default_fee' => 'الأجرة الافتراضية',
        'default_office_share' => 'حصة المكتب الافتراضية',
        'office_share_mode' => 'طريقة حساب حصة المكتب',
        'office_share_percent' => 'نسبة حصة المكتب من الأجرة',
        'max_open_orders_per_captain' => 'الحد الأقصى للطلبات المفتوحة لكل كابتن',
        'work_day_start' => 'بداية يوم العمل',
        'invoice_show_old_currency' => 'إظهار العملة القديمة على الفاتورة',
        'alert_sound_enabled' => 'صوت التنبيه',
        'waiting_alert_minutes' => 'مدة تنبيه الانتظار بالدقائق',
        'late_alert_minutes' => 'مدة تنبيه التأخير بالدقائق',
    ],
];
