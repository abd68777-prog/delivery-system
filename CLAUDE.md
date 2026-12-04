# قواعد الباك إند — Delivery System

Laravel 13 REST API لنظام إدارة طلبات التوصيل (DeepCode، المرحلة الأولى).
القواعد هنا ملزمة لكل كود يُكتب في هذا المستودع.

## المراجع

- **وثيقة المتطلبات** `docs/DeepCode-Delivery-System-SRS-v1.0.pdf` (محلي فقط، في `.gitignore`): المرجع الحاكم عند أي تعارض.
- **عقد الـ API** [docs/openapi.yaml](docs/openapi.yaml): أسماء المسارات وشكل الطلب والاستجابة ورموز الأخطاء وأحداث Reverb. أي endpoint يُبنى أو يتغيّر يُحدَّث هنا أولًا.
- **Postman** [docs/postman/](docs/postman/): أي endpoint يُبنى أو يتغيّر يُضاف في `docs/postman/build.mjs` (الاسم = `summary` في openapi، body مثال عربي، Tests، وحفظ المعرّفات)، مع سيناريو القبول الذي صار ممكنًا، ثم `npm run postman:build`. اختبار `PostmanCollectionTest` يفشل إن نقص endpoint أو اختلف اسمه.
- **المهام**: قاعدة «مهام الباك إند» في Notion (صفحة Delivery-System Project - backendTasks). مهمة واحدة في كل مرة، بالترتيب.

## قواعد العمل (من الوثيقة)

1. **المبالغ** أعداد صحيحة (`integer`) بالليرة السورية الجديدة وحدها، بلا كسور ولا `float`.
2. **الأوقات** من ساعة الخادم فقط، بتوقيت `Asia/Damascus` (`APP_TIMEZONE`)، وتُرسل ISO-8601 مع الإزاحة. الواجهة لا تعتمد على ساعة الجهاز.
3. **يوم العمل** يبدأ 06:00 (من الإعدادات `work_day_start`) لا عند منتصف الليل. كل فلاتر `from`/`to` أيام عمل.
4. **لا حذف** للطلبات ولا للكباتن ولا للدفعات أبدًا: لا endpoints حذف، ولا `delete()` عليها. الإيقاف والإلغاء حالات.
5. **كل عملية تغيّر بيانات تُسجَّل** في سجل العمليات (إضافة فقط، لا تعديل ولا حذف منه، ولا للمدير).
   استخدم `App\Services\ActivityLogger` (`logCreated` / `logChanges` / `log` / `logFor`) **داخل نفس `DB::transaction`** التي تغيّر البيانات؛ يرفض الكتابة خارجها. كل موديل يُسجَّل يُضاف للـ morph map في `AppServiceProvider` باسم من `EntityType`.
6. **الصلاحيات تُفحص على الخادم** (Policies / Form Requests). الدوران: `admin` (المدير) و `staff` (الموظف).
   - المصفوفة §4.2 في مكان واحد: `UserRole::permissions()`، والصلاحيات في `App\Enums\Permission` (كل صلاحية Gate بنفس الاسم).
   - افحص **الصلاحية لا الدور**: `->can(Permission::CaptainsManage->value)` أو `$user->hasPermission(...)`، لا `isAdmin()`.
   - حقول المدير (رصيد الكابتن، الحصة عند الحاجة) تُضاف في الـ Resource بـ `$this->when($request->user()?->hasPermission(Permission::AccountingManage), ...)` فلا تُرسل للموظف أصلًا.
7. **رسائل الرفض عربية** تقول السبب والمطلوب، لا «حدث خطأ». النصوص في `lang/ar` فقط، لا نصوص عربية داخل الكود:
   - أخطاء الـ API في [lang/ar/errors.php](lang/ar/errors.php) مفتاحها رمز الخطأ.
   - رسائل التحقق في [lang/ar/validation.php](lang/ar/validation.php).
8. **رقم الموبايل** يُوحَّد على الخادم إلى `09…` (`+963` و `00963` و `963`).

## شكل الـ API

- كل المسارات تحت `/api/v1` (عدا `/broadcasting/auth` و `/up`).
- النجاح: `{ "data": ..., "meta": ... }`، و `meta` للقوائم المرقّمة فقط. الاستثناء الوحيد `GET /api/v1/me` يرجع object مباشرة `{ id, name, email, role }` (متفق عليه مع الواجهة).
- الخطأ: `{ "message": "...", "code": "...", "errors": {...}, "context": {...} }` (`errors` لـ 422 فقط، و `context` عند الحاجة).
  - كل رفض عمل يُرمى `throw new ApiException(ErrorCode::X, context: [...])`، وحالة HTTP تأتي من الرمز نفسه (`ErrorCode::status()`: رفض العمل 409).
  - رمز جديد = حالة في `App\Enums\ErrorCode` + رسالة في `lang/ar/errors.php` + سطر في `ErrorCode` بـ `docs/openapi.yaml`. اختبار `ErrorCodeTest` يفشل إن نقص واحد منها.
  - أخطاء التحقق و401 و403 و404 و405 و429 و500 تتحول لنفس الشكل في `bootstrap/app.php`.
- **العقد ملزم للاستجابات:** كل schema استجابة في `docs/openapi.yaml` لها `required` بكل حقل يُرسل دائمًا (الذي يقبل `null` يبقى مطلوبًا)، وغلاف `data` (و`meta`) مطلوب. الحقل الذي يصل لدور واحد فقط (`balance`، و`office_share` للموظف) يبقى اختياريًا. الواجهة تولّد أنواعها من العقد.
  - كل `getJson`/`postJson`… في الاختبارات يُفحص تلقائيًا على العقد (`tests/Concerns/ValidatesOpenApiContract.php`): الحقول المطلوبة والأنواع والـ enums، والحالة 2xx يجب أن تكون موثّقة. أي حقل جديد في Resource يُضاف للعقد مع `required`.
- **سجل العمليات:** كل حقل يُكتب في `before`/`after` له اسم عربي في [lang/ar/activity.php](lang/ar/activity.php) (يُرسل `label` في `changes`)؛ الاختبار الذي يسجّل حقلًا بلا اسم يفشل.
- **التحديث اللحظي (Reverb):** كل عملية تغيّر طلبًا أو بطاقة كابتن أو الإعدادات تُطلق حدثها من `app/Events` داخل نفس الـ transaction (`event(new OrderUpdated(...))`):
  - الأحداث `ShouldDispatchAfterCommit`، فتُرسل بعد الـ commit فقط.
  - تحمل معرّفات فقط، والحمولة تُبنى في الـ worker على طابور `realtime` بلا مستخدم، فلا حقول مدير فيها.
  - أي حدث أو قناة جديدة تُضاف إلى `x-realtime` في العقد، ويُختبر بـ `Event::fake` في `RealtimeTest`.
- لا نص عربي داخل `app` و `config` و `routes` و `bootstrap`؛ اختبار `NoArabicInCodeTest` يتحقق من ذلك.
- المبالغ في الـ Resources أعداد صحيحة (`int`).
- كل response يحمل الهيدر `X-Server-Time`.

## المصادقة (قرار)

المصادقة عبر **Clerk** لا Sanctum: الواجهة تسجّل الدخول بـ Clerk، والـ API يتحقق من توكن Clerk (`Authorization: Bearer`) بكل request عبر الـ guard `clerk`.

- لا كلمات سر مخزنة في قاعدة بياناتنا. المستخدم يُضاف بالإيميل والدور.
- ربط حساب Clerk بالمستخدم أول مرة بالإيميل **المؤكَّد** فقط (`email_verified`).
- المستخدم الموقوف يُرفض بكل request (`ACCOUNT_INACTIVE`).

قسم المصادقة في `docs/openapi.yaml` (login / logout / password / `ACCOUNT_LOCKED`) قديم ويُحدَّث ليطابق هذا القرار.

## البنية التحتية (قرار)

| | التطوير المحلي (Laragon) | Docker / الإنتاج |
|---|---|---|
| قاعدة البيانات | SQLite | MySQL 8.4 |
| الكاش والطابور والجلسات | `database` | `redis` |
| البث | `log` | Laravel Reverb |

الإنتاج على VPS: `docker-compose.prod.yml` و`deploy.sh` (HTTPS بـ nginx وLet's Encrypt، والواجهة على نفس الدومين)، والدليل [docs/DEPLOY.md](docs/DEPLOY.md).

Redis في Docker لأن الإسناد الذري والبث اللحظي يحتاجان أقفالًا وطابورًا سريعين.

## الأوامر

```bash
docker compose run --rm dev php artisan test    # الاختبارات على MySQL (delivery_testing)، على الكود الحي
vendor/bin/pint                                  # التنسيق
vendor/bin/phpstan analyse --memory-limit=1G     # التحليل الثابت (Larastan، level 6)
```

قبل إنهاء أي مهمة يجب أن تنجح الثلاثة.

لا `config:cache` ولا `optimize` داخل `dev`: المجلد مربوط، فيُكتب `bootstrap/cache/config.php` ويتجاهل Laravel معه `phpunit.xml` (الاختبارات تقرأ `delivery`). إن وُجد: `docker compose run --rm dev php artisan config:clear`. حارس القاعدة في `TestCase::createApplication()` قبل `RefreshDatabase`، لا في `setUp()`.

الخدمات (`app` و`queue` و`reverb` و`scheduler`) تشغّل الكود المبني في الـ image بلا ربط للمجلد، مع config cache وopcache بلا فحص ملفات (ربط المجلد على Windows جعل كل طلب 0.15–5 ثوانٍ). أي تعديل على الكود يظهر في الخادم (وفي Newman) بعد `docker compose up -d --build` فقط.

## أسلوب الكود

- اتبع الموجود: Form Requests للتحقق، Policies للصلاحيات، Resources للاستجابات، Enums للحالات.
- كل ميزة مع اختبار Feature يغطي الصلاحيات ورسائل الرفض.
- لا `@phpstan-ignore` ولا baseline: أصلح السبب.
