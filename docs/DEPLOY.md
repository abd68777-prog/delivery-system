# النشر على الـ VPS

دليل لمسؤول السيرفر: من سيرفر فاضي إلى نظام شغّال على `https://DOMAIN`.

**كل شي على دومين واحد وعبر HTTPS فقط:**

| العنوان | الخدمة |
|---|---|
| `https://DOMAIN/` | الواجهة (Next.js، من مستودعها) |
| `https://DOMAIN/api/v1/` | الـ API (هذا المستودع) |
| `wss://DOMAIN/app/...` | التحديث اللحظي (Reverb) |
| `https://DOMAIN/docs` | توثيق الـ API لفريق الواجهة (العقد `docs/openapi.yaml`) |

**الملفات:**
- `docker-compose.prod.yml`: كل الخدمات.
- `docker/nginx/prod/`: nginx مع HTTPS.
- `.env.production.example`: الإعدادات.
- `deploy.sh`: النشر والتحديث.

## المتطلبات

- **السيرفر:** Linux عليه Docker Engine مع Compose v2 (`docker compose version`).
- **الموارد:** 2 GB RAM على الأقل.
- **المنافذ 80 و443 مفتوحة للإنترنت:**
  - 80 لشهادة Let's Encrypt ولإعادة التوجيه.
  - 443 للنظام.
- **DNS:** سجل `A` للدومين يشير إلى IP السيرفر، قبل أول نشر.
- **Git:** وصول للمستودعين، الـ API والواجهة.

## أول نشر

```bash
# 1. المستودعان جنب بعض (FRONTEND_PATH الافتراضي ../delivery-frontend)
git clone <repo-backend>  delivery-system
git clone <repo-frontend> delivery-frontend
cd delivery-system

# 2. الإعدادات
cp .env.production.example .env
nano .env        # املأ كل قيمة فارغة (الشرح داخل الملف)

# 3. مفتاح Laravel (مرة واحدة، ويبقى نفسه دائمًا)
echo "base64:$(openssl rand -base64 32)"
#    انسخ الناتج إلى APP_KEY في .env

# 4. النشر
chmod +x deploy.sh
./deploy.sh --no-pull
```

**ماذا يفعل `deploy.sh`:**
1. يتحقق من وجود القيم الأساسية في `.env`.
2. يبني الـ image، ويشغّل الخدمات.
3. حاوية `app` تشغّل عند بدايتها:
   - `migrate`.
   - الـ seeders: الإعدادات، وأسباب الإلغاء، وأول مدير من `FIRST_MANAGER_EMAIL`.
   - `optimize`.
4. **في أول مرة فقط:** يطلب شهادة Let's Encrypt للدومين ويعيد تحميل nginx. قبلها يعمل nginx بشهادة مؤقتة.
5. يفحص `https://DOMAIN/api/v1/health`، ويتوقف برسالة واضحة إن لم يجب.

**بعد النشر:** المدير الأول يسجّل الدخول من الواجهة بإيميله (Clerk)، ثم يضيف باقي المستخدمين من شاشة المستخدمين.

**بعد أول نشر:** امشِ على [قائمة الفحص](DEPLOY_CHECKLIST.md) بندًا بندًا.

## التحديث

```bash
cd delivery-system
./deploy.sh        # git pull ثم بناء وتشغيل وmigrate وفحص
```

الحاويات تُنشأ من جديد من الـ image الجديد، فيُعاد تشغيل الطابور وReverb تلقائيًا ويأخذان الكود الجديد. لا حاجة لـ `queue:restart`.

إن تغيّرت الواجهة: `git -C ../delivery-frontend pull`، ثم `./deploy.sh`.

## لماذا لا Supervisor ولا cron؟

كل عملية في حاوية خاصة بها، وDocker يعيد تشغيلها إن توقفت أو بعد إعادة تشغيل السيرفر (`restart: unless-stopped`):

| بدل | الخدمة |
|---|---|
| Supervisor للطابور | `realtime`: أحداث Reverb وحدها، فلا ينتظر التحديث اللحظي خلف شغل آخر. و`queue`: باقي الشغل (`default,realtime`). `--max-time=3600` يعيد تشغيلهما كل ساعة لتحرير الذاكرة. |
| Supervisor لـ Reverb | `reverb`: `reverb:start` على 8080، داخل الشبكة فقط، وnginx يمرّر له `/app`. |
| cron للـ Scheduler | `scheduler`: `schedule:work`، يشغّل المهام المجدولة كل دقيقة. |
| تجديد الشهادة | `certbot`: `certbot renew` مرتين يوميًا. nginx يعيد تحميل الشهادة كل 6 ساعات. |

**الشرط الوحيد:** خدمة Docker نفسها تبدأ مع السيرفر (`systemctl enable docker`).

## التوقيت

النظام كله على توقيت دمشق (UTC+3 طوال السنة):
- `TZ=Asia/Damascus` في كل الحاويات.
- MySQL بـ `--default-time-zone=+03:00`.
- Laravel بـ `APP_TIMEZONE=Asia/Damascus`.

يوم العمل يبدأ 06:00 من إعدادات النظام.

## التحقق بعد النشر

```bash
curl -i https://DOMAIN/api/v1/health                 # 200، والهيدر X-Server-Time بتوقيت +03:00
curl -I http://DOMAIN/                               # 301 إلى https
docker compose -f docker-compose.prod.yml ps         # كل الخدمات Up، وmysql وredis healthy
```

**التحديث اللحظي:**
1. افتح الواجهة على جهازين بحسابين.
2. أنشئ طلبًا من الأول: يظهر على الثاني خلال أقل من ثانيتين.
3. في أدوات المطوّر، اتصال `wss://DOMAIN/app/...` بحالة 101.

## السجلات والأعطال

```bash
docker compose -f docker-compose.prod.yml logs -f --tail=100 app nginx    # الطلبات والأخطاء
docker compose -f docker-compose.prod.yml logs -f realtime queue reverb   # البث اللحظي
docker compose -f docker-compose.prod.yml exec app tail -f storage/logs/laravel-$(date +%F).log
```

| العَرَض | السبب الأرجح |
|---|---|
| `/` يرجع 502 | الواجهة غير مبنية: المجلد `FRONTEND_PATH` غير موجود، أو حاوية `frontend` متوقفة. |
| الـ API يرجع 401 لكل طلب | `CLERK_ISSUER` أو `CLERK_JWT_KEY` ليسا لنسخة Clerk الإنتاجية. |
| `/api/v1/health` يرجع 503 و`queue: failed` | حاوية `queue` أو `realtime` أو `scheduler` متوقفة (لا worker نفّذ مهمة خلال 5 دقائق). اسم الطابور في سجل Laravel. بعد تشغيل السيرفر من جديد ينتظر الفحص دقيقة حتى أول مهمة. |
| WebSocket يُرفض (4009) | `FRONTEND_URL` لا يطابق دومين الواجهة حرفيًا (`https://` بلا `/` في الآخر). |
| فشل طلب الشهادة | سجل DNS لم يصل بعد، أو المنفذ 80 مغلق. |

### Sentry

الأخطاء غير المتوقعة (500) والـ tracing (10% من الطلبات) وسجلات `warning` وما فوق تصل لمشروع `ego-delivery-server` في Sentry. رفض العمل (`ApiException`) لا يُرسل، ولا أجسام الطلبات (فيها أسماء الزبائن وأرقامهم).

في `.env` على السيرفر:

```dotenv
SENTRY_LARAVEL_DSN=...        # من Sentry: Project Settings > Client Keys (DSN)
SENTRY_ENABLE_LOGS=true
LOG_STACK=daily,sentry_logs
```

ثم `docker compose -f docker-compose.prod.yml up -d --force-recreate app queue realtime scheduler`. الـ `release` هو رقم الـ commit: يمرّره `deploy.sh` وقت البناء فيُحفظ في الـ image، ويبقى مع أي إعادة تشغيل. بلا DSN لا يُرسل شيء.

### تنبيهات Telegram

عبر بوت المراقبة الموجود (Deep Code Monitor)، وكل رسالة تبدأ باسم المشروع (`APP_NAME`). في `.env` على السيرفر:

```dotenv
TELEGRAM_BOT_TOKEN=...   # توكن البوت من BotFather
TELEGRAM_CHAT_ID=...     # المحادثة التي تصلها التنبيهات
```

ثم `docker compose -f docker-compose.prod.yml up -d --force-recreate app queue realtime scheduler`. بلا القيمتين لا يُرسل شيء.

| التنبيه | متى | التكرار |
|---|---|---|
| ⚠️ فشلت مهمة بالخلفية | job فشل نهائيًا (اسمه وطابوره وسببه، والأرقام مخفية) | مرة كل 10 دقائق لكل نوع job |
| 🔴 طابور متوقف | لا worker على طابور منذ 5 دقائق (يفحصه الـ `scheduler` كل دقيقة) | كل ساعة حتى يعود |
| 🟢 عاد يعمل | بعد تنبيه التوقف | مرة |

توقّف الـ `scheduler` نفسه لا يصل هنا (هو من يفحص): يصل من Sentry Crons ومن مراقبة `/health`.

**Crons:** مهمة `QueueHeartbeat` على طابور `default` تسجّل حضورها كل دقيقة في monitor واحد `queue-heartbeat-default` (الخطة المجانية فيها monitor واحد). إذا غابت 5 دقائق متتالية يفتح Sentry issue وينبّه، فالسبب توقّف الـ `scheduler` أو حاوية `queue`. توقّف حاوية `realtime` وحدها لا يظهر هنا، لأن حاوية `queue` تخدم طابور `realtime` أيضًا فيستمر البث.

## لما يكبر الشغل

الكود جاهز لبيانات أكبر: القوائم والتقارير والإحصائيات بعدد ثابت من الاستعلامات على فهارس. الذي يُرفع مع زيادة الأجهزة والبيانات هو الإعدادات:

| العَرَض | ماذا يُرفع | أين |
|---|---|---|
| الطلبات تبطؤ حين تعمل أجهزة كثيرة معًا | عدد عمّال PHP-FPM `pm.max_children` (20). كل عامل ~30–60MB | `docker/php/www.conf`، ثم `./deploy.sh --no-pull` |
| 429 «طلبات كثيرة» في المكتب | `API_RATE_LIMIT` (طلبات بالدقيقة لكل IP، والمكتب كله IP واحد) | `.env` |
| التصدير أو الأعمال الخلفية تتأخر | `QUEUE_WORKERS` (عمّال `queue`، والتحديث اللحظي له عامله `realtime`) | `.env` |
| التقارير تبطؤ مع كِبَر البيانات | `MYSQL_BUFFER_POOL` (512M): حتى نصف ذاكرة السيرفر | `.env` |
| MySQL يرفض اتصالات | `MYSQL_MAX_CONNECTIONS` (100): أكبر من عمّال FPM + الطوابير | `.env` |

بعد تعديل `.env`: `docker compose -f docker-compose.prod.yml up -d`.

## الحماية

- **HTTPS فقط:** HTTP يُحوَّل لـ HTTPS، وHSTS سنة.
- **الهيدرز:** `X-Frame-Options` و`X-Content-Type-Options` و`Referrer-Policy` و`Permissions-Policy`، وnginx لا يكشف إصداره.
- **ما هو مفتوح للإنترنت:** 80 و443 فقط. MySQL وRedis وReverb داخل شبكة Docker. من Reverb يمرّ `/app/` (WebSocket) فقط، وواجهته `/apps/` لا تُفتح للخارج.
- **أكبر طلب 5MB:** الشعار 2MB على الأكثر.
- **`/docs`:**
  - السكربت مثبّت بإصدار وبصمة (SRI) في `DocsController`، وCSP تمنع الصفحة من الاتصال بغير السيرفر.
  - **للتحديث:** غيّر الإصدار ثم البصمة:
    `curl -sL <الرابط> | openssl dgst -sha384 -binary | openssl base64 -A`
- **الأوامر المدمّرة ممنوعة في الإنتاج:** `migrate:fresh` و`db:wipe` وأمثالها ترفض العمل (`DB::prohibitDestructiveCommands`).

## الرجوع لإصدار سابق

```bash
git log --oneline -5
git checkout <commit-سابق>
./deploy.sh --no-pull
```

الـ migrations لا تُرجَع تلقائيًا. كلها إضافات (أعمدة وفهارس)، فالكود الأقدم يعمل معها.

## النسخ الاحتياطي

النسخ الاحتياطي من خدمات شركة السيرفر. البيانات كلها في volume اسمه `delivery_mysql-data`، والشعار المرفوع في `delivery_storage`. هذان هما ما يجب أن يشملهما النسخ.

## ما تحتاجه الواجهة (Next.js)

- **`Dockerfile` في جذر مستودعها:**
  - يبني بـ `output: 'standalone'`.
  - يشغّل `node server.js` على المنفذ 3000 و`HOSTNAME=0.0.0.0`.
- **الـ API على نفس الأصل:** `NEXT_PUBLIC_API_URL=https://DOMAIN/api/v1`، أو مسار نسبي `/api/v1`.
- **Reverb:**
  - `NEXT_PUBLIC_REVERB_HOST=DOMAIN`
  - `NEXT_PUBLIC_REVERB_PORT=443`
  - `NEXT_PUBLIC_REVERB_SCHEME=https`
  - `NEXT_PUBLIC_REVERB_APP_KEY` = قيمة `REVERB_APP_KEY` في `.env` هنا.
- **Clerk:** مفاتيح النسخة الإنتاجية.

قيم `NEXT_PUBLIC_*` تُثبَّت وقت البناء، فتُكتب في `.env.production` داخل مستودع الواجهة قبل `./deploy.sh`.
