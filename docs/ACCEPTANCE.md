# اختبار القبول

كل بند في وثيقة المتطلبات مقابل الاختبار الذي يثبته. الاختبارات تعمل على MySQL، وكل استجابة فيها تُفحص تلقائيًا على العقد [openapi.yaml](openapi.yaml).

```bash
docker compose run --rm dev php artisan test     # كل الاختبارات
node docs/postman/run.mjs                        # السيناريوهات على السيرفر الشغّال (Newman)
```

**آخر تشغيل (2026-12-04):**
- `php artisan test`: 480 اختبارًا ناجحًا.
- Newman: 143 طلبًا و414 فحصًا بلا فشل.

**التوثيق لفريق الواجهة:** `/docs` على السيرفر، مثل `https://DOMAIN/docs`، ومحليًا `http://localhost:8000/docs` (أو منفذ `APP_PORT`).
- الصفحة تعرض العقد نفسه، وفيه المسارات والأمثلة ورموز الرفض وأحداث Reverb، مع تجربة الطلبات.
- الملف الخام على `/docs/openapi.yaml`، ومنه تُولَّد أنواع TypeScript.

## جدول الانتقالات (§2.4)

| # | الانتقال | من ينفّذه | الاختبار |
|---|---|---|---|
| 01 | إنشاء دون كابتن ← جديد | موظف / مدير | `OrderCreationTest::an_order_without_a_captain_waits_with_the_default_fee` |
| 02 | إنشاء مع كابتن ← مع الكابتن | موظف / مدير | `OrderCreationTest::an_order_given_to_an_available_captain_is_with_him_and_printed` |
| 03 | إسناد كابتن | موظف / مدير | `OrderAssignmentTest::a_waiting_order_is_assigned_to_an_available_captain` |
| 04 | تبديل الكابتن | موظف / مدير | `OrderAssignmentTest::reassigning_*` (أربعة اختبارات) |
| 05 | سحب الكابتن ← جديد | موظف / مدير | `OrderAssignmentTest::unassigning_sends_the_order_back_to_waiting_and_frees_the_captain` |
| 06 | تم التوصيل | موظف / مدير | `OrderDeliveryTest::staff_closes_the_order_with_the_server_time` |
| 07 | إلغاء مع سبب | مدير | `OrderCancelReopenTest::the_admin_cancels_a_waiting_order_with_a_reason_and_a_note` |
| 08 | إعادة فتح، إن لم يُقفل بدفعة | مدير | `OrderCancelReopenTest::the_admin_reopens_a_delivered_order_with_the_same_captain`، و`an_order_counted_in_a_payment_cannot_be_reopened` |

**الجدول كاملًا، المسموح والممنوع:** `OrderStateMachineTest`.
- كل انتقال من 01 إلى 08 من حالته الصحيحة.
- كل انتقال خارج الجدول يُرفض ويُذكر فيه الحال الحالية (`forbiddenTransitions`).
- الحالات النهائية لا تُغادر إلا بإعادة فتح طلب «تم التوصيل».
- كل انتقال يحتاج صلاحيته، والتاريخ يُبنى من السجل.

**لا حذف للطلبات:** لا endpoint حذف أصلًا، و`ActivityLogApiTest::the_log_cannot_be_changed_or_deleted_over_the_api` يتحقق من السجل.

## مصفوفة الصلاحيات (§4.2)

- **المصفوفة كاملة:** `Auth/PermissionMatrixTest`.
  - كل سطر من المصفوفة للدورين.
  - كل صلاحية مغطاة.
  - المستخدم الموقوف بلا صلاحيات.
  - الرفض على الخادم لا في الواجهة.
- **إضافة إلى ذلك، كل ميزة تختبر رفض الموظف بنفسها**، مثل:
  - `OrderCancelReopenTest::staff_can_neither_cancel_nor_reopen`
  - `OrderEditTest::staff_cannot_edit_the_office_share`
  - `PaymentTest::staff_are_refused`
  - `UserManagementTest::staff_cannot_use_the_users_screen`
  - `ActivityLogApiTest::staff_cannot_read_the_log`
  - `ReportTest` و`StatsTest` (403 للموظف).
- **حقول المدير لا تصل للموظف أصلًا:**
  - `OrderCreationTest::the_admin_sees_the_office_share_fixed_on_the_order`
  - `AccountingTest::the_balance_shows_in_the_captains_list_and_file_for_the_admin_only`
  - `RealtimeTest::the_payloads_match_the_contract_and_carry_no_admin_field`
- **Newman:** فولدر «3. الصلاحيات» يكرر الرفض على السيرفر الشغّال.

## المحاسبة (§4.5)

| البند | الاختبار |
|---|---|
| مثال الوثيقة حرفيًا: 1,190 مستحق، دفع 700، بقي 490، و4 طلبات بعدها، فصار 690 | `AccountingTest::the_srs_example_word_for_word` |
| الرصيد = حصص «تم التوصيل» − الدفعات غير الملغاة | `AccountingTest::only_delivered_orders_and_payments_that_are_not_cancelled_count` |
| حصة صفر = مستحق صفر | `AccountingTest::a_zero_share_gives_a_zero_account` |
| دفعة جزئية تُقفل الطلبات المحسوبة | `PaymentTest::a_partial_payment_leaves_the_rest_and_locks_the_delivered_orders` |
| لا دفعة أكبر من الرصيد، فلا رصيد سالب | `PaymentTest::more_than_the_balance_is_refused_and_nothing_is_saved` |
| الطلب المقفل: لا أجرة ولا حصة ولا إعادة فتح | `PaymentTest::a_locked_order_refuses_fee_share_and_reopen` |
| إلغاء آخر دفعة فقط، يفتح طلباتها وتبقى مشطوبة | `CancelPaymentTest::cancelling_brings_the_balance_back_and_opens_the_orders`، و`only_the_last_payment_can_be_cancelled` |
| ضغطتان على الحفظ = دفعة واحدة | `PaymentTest::a_retry_with_the_same_client_uuid_does_not_deduct_twice`، و`CancelPaymentTest::a_double_click_does_not_cancel_a_second_payment` |

## الإسناد والدور ومنع التضارب (§3.4)

| البند | الاختبار |
|---|---|
| الدور: الأطول انتظارًا أولًا (مثال أحمد وسامر وخالد) | `CaptainQueueTest::the_srs_example_the_longest_waiting_comes_first` |
| الحد الأقصى من الإعدادات | `OrderCreationTest::a_full_absent_or_inactive_captain_is_refused_and_nothing_is_saved` |
| اختيار المشغول بتأكيد فيه عنوان طلبه الحالي | `OrderAssignmentTest::a_busy_captain_needs_a_confirmation_showing_his_current_address` |
| حماية الخادم: آخر مكان للأول، والثاني يبقى طلبه مفتوحًا | `OrderAssignmentTest::the_last_place_goes_to_the_first_request_and_the_second_order_stays_waiting` |
| يعود متاحًا حين تُغلق أو تُلغى أو تُسحب كل طلباته | `OrderDeliveryTest::the_captain_is_freed_and_goes_to_the_end_of_the_queue`، و`OrderCancelReopenTest::cancelling_frees_the_captain` |
| تعديل من جهازين: الثاني يُرفض بـ `STALE_ORDER` ويعرف من عدّل | `ConcurrencyGuardsTest::an_order_changed_since_is_stale_with_who_changed_it` |
| ضغطتان على الحفظ = طلب واحد | `ConcurrencyGuardsTest::a_duplicate_arriving_at_the_same_moment_gets_the_first_record` |

حماية الخادم قفل على صف الكابتن داخل نفس الـ transaction (`lockForUpdate`)، فطلبان في اللحظة نفسها يمرّان واحدًا بعد الآخر، والثاني يرى العدد الجديد.

## يوم العمل 06:00 والوقت (§3.2، §4.6، §7)

- **`WorkDayTest`:**
  - الساعة 02:00 تتبع يوم العمل السابق.
  - البداية من الإعدادات.
  - كل الأوقات بتوقيت دمشق.
- **الفلاتر بأيام العمل:**
  - `OrderReadTest::from_and_to_are_work_days_starting_at_six`
  - `ActivityLogApiTest::it_filters_by_work_days_that_start_at_six`
  - `ReportTest`
  - `StatsTest`
- **ساعة الخادم فقط:** `OrderDeliveryTest::staff_closes_the_order_with_the_server_time`، والهيدر `X-Server-Time` على كل استجابة (`Auth/ClerkAuthenticationTest::responses_carry_the_server_time`).

## الأداء (§7)

| المتطلب | الحد | المقاس | الاختبار الآلي |
|---|---|---|---|
| البحث برقم الموبايل | أقل من ثانية | 14–18 ms | `CustomerApiTest::lookup_takes_under_a_second_among_50000_customers` |
| حفظ الطلب | أقل من ثانيتين | 33–71 ms | `OrderCreationTest::saving_takes_under_two_seconds` |
| وصول التحديث اللحظي للأجهزة | أقل من ثانيتين | 80 ms كحد أقصى | `RealtimeTest` (الأحداث وقناتها وطابورها) |

**ظروف القياس:**
- على السيرفر الشغّال (Docker على لابتوب التطوير، 2026-12-04)، بتوكن موظف حقيقي.
- 20 بحثًا و20 طلبًا محفوظًا.
- جهازان مشتركان على `private-office` عبر Reverb. الزمن من إرسال طلب الحفظ حتى وصول `order.created` لكل جهاز.
- **على نسخة الإنتاج** عبر `wss://` و443: أقصى زمن 94 ms.

**القوائم والتقارير والإحصائيات بعدد ثابت من الاستعلامات مهما كبرت البيانات.** هذا مفحوص في:
- `OrderReadTest`
- `CaptainQueueTest`
- `AccountingTest`
- `StatsTest`

## باقي المتطلبات غير الوظيفية (§7)

| البند | الاختبار |
|---|---|
| لا نص عربي داخل الشيفرة، والنصوص في `lang/ar` | `Unit/NoArabicInCodeTest` |
| المبالغ أعداد صحيحة بالليرة الجديدة | `MoneyTest`، والعقد (`Money`: integer) |
| كل عملية تغيّر بيانات تُسجَّل، والسجل للإضافة فقط | `ActivityLoggerTest`، و`ActivityLoggerTransactionTest`، و`ActivityLogApiTest` |
| الحساب الموقوف يُرفض فورًا على كل الأجهزة | `Auth/ClerkAuthenticationTest::a_deactivated_user_is_rejected_on_every_request`، و`RealtimeTest::a_deactivated_user_is_told_on_their_own_channel` |
| لا يُوقف آخر مدير ولا يوقف المدير نفسه | `UserManagementTest::the_last_active_admin_cannot_be_deactivated`، و`an_admin_cannot_deactivate_themselves` |
| رسائل الرفض عربية برمز ثابت | `Unit/ErrorCodeTest`، و`ErrorResponseTest` |
| API موحّد بإصدار `/api/v1` | كل المسارات، و`PostmanCollectionTest` يطابق العقد والمجموعة |
| HTTPS | [DEPLOY.md](DEPLOY.md): nginx مع Let's Encrypt، وHTTP يُحوَّل لـ HTTPS |
| التوكن: موقَّع من Clerk، بمُصدِرها و`azp` الواجهة، وله انتهاء | `Auth/ClerkAuthenticationTest::requests_without_a_valid_token_are_unauthenticated` |
| ملفات Excel: النص يُكتب نصًا، لا صيغة (formula injection) | `ReportExportTest::text_typed_by_users_is_written_as_text_never_as_a_formula` |
| `/docs`: سكربت مثبّت ببصمة، وCSP لا تسمح بالاتصال بغير السيرفر | `DocsTest::the_script_is_pinned_and_the_page_talks_to_this_server_only` |
| الإحصائيات: الفترة سنة على الأكثر، فلا طلب يستهلك ذاكرة السيرفر | `StatsTest::the_period_is_at_most_a_year` |
| لا N+1: أي علاقة تُحمَّل كسولًا ترمي خطأ خارج الإنتاج | `Model::preventLazyLoading` في `AppServiceProvider`، وكل الاختبارات تمرّ معه |

## ما يبقى بعد النشر

- **على سيرفر العميل:** health عبر HTTPS، والتحديث اللحظي بين جهازين ([DEPLOY.md](DEPLOY.md)، «التحقق بعد النشر»).
- **تسليم المستودع الخاص للعميل:** بعد السداد الكامل (§7).
