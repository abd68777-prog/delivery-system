# Delivery System

نظام توصيل مبني على **Laravel 13** (PHP 8.3) مع **Sanctum** للمصادقة عبر الـ API.

---

> **النشر على السيرفر (الإنتاج):** [docs/DEPLOY.md](docs/DEPLOY.md).
> **توثيق الـ API:** `/docs` على السيرفر (مثل http://localhost:8000/docs)، و**اختبار القبول:** [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md).

## تشغيل المشروع بالدوكر

### المتطلبات

- [Docker Desktop](https://www.docker.com/products/docker-desktop/) (أو Docker Engine + Docker Compose v2)
- Git

ما بتحتاج PHP ولا Composer ولا Node على جهازك، كلشي بيشتغل جوا الحاويات.

### التشغيل لأول مرة

```bash
git clone https://github.com/abd68777-prog/delivery-system.git
cd delivery-system
cp .env.example .env
docker compose up -d --build
```

أول بيلد بياخد وقت (عم ينزّل الصور ويبني إضافات PHP). بعدها التشغيل بيصير خلال ثواني.

**الحاويات بتشغّل الكود المبني جوّا الـ image، مش مجلد المشروع:** ربط المجلد على Docker Desktop (Windows/macOS) بطيء جداً (كل طلب كان ياخد 0.15–5 ثواني، وصار ~10ms). لهيك:
- أي تعديل على كود الباك إند ما بيبيّن بالسيرفر إلا بعد `docker compose up -d --build`.
- الاختبارات والأوامر على الكود الحي من خدمة `dev` (ما بتشتغل مع `up`): `docker compose run --rm dev php artisan test`.
- اللوغز والشعار المرفوع بـ volume اسمه `storage`.

افتح المشروع على: **http://localhost:8000**

عند أول تشغيل، سكربت الـ entrypoint بيعمل تلقائياً:

1. `composer install` إذا مجلد `vendor/` مش موجود
2. نسخ `.env.example` إلى `.env` إذا الملف مش موجود
3. توليد `APP_KEY` إذا كان فاضي (بالتطوير بس؛ بالإنتاج لازم ينبعت كمتغير بيئة وإلا الـ container ما بيشتغل)
4. تشغيل الـ migrations على MySQL (`RUN_MIGRATIONS`)
5. تشغيل الـ seeders، ومنها المدير الأول (`RUN_SEEDERS`). كلها آمنة إذا انعادت، فما بيتكرر شي

الـ image كاملة لحالها (الكود والـ vendor والـ assets جواها)، فبتشتغل كمان بدون ربط مجلد المشروع، مثلاً على السيرفر.

### الخدمات

| الخدمة | الوظيفة | المنفذ على جهازك |
|---|---|---|
| `app` | PHP-FPM 8.3 (التطبيق) | — |
| `nginx` | سيرفر الويب | `8000` |
| `mysql` | قاعدة البيانات MySQL 8.4 | `3307` |
| `redis` | الكاش والطوابير والجلسات | `6380` |
| `queue` | `php artisan queue:work` | — |
| `scheduler` | `php artisan schedule:work` | — |
| `reverb` | سيرفر WebSocket للبث المباشر (Reverb) | `8080` |

> المنافذ `3307` و `6380` مختارة عشان ما تتعارض مع MySQL أو Redis شغّالين محلياً (مثلاً Laragon).

### تسجيل الدخول (Clerk)

تسجيل الدخول بيصير بالواجهة عن طريق Clerk (إيميل + كلمة سر، وكود OTP عند التسجيل). الـ API بيتحقق من توكن Clerk (`Authorization: Bearer ...`) بكل طلب، وما في كلمات سر مخزنة بقاعدة بياناتنا.

**1. الإعدادات بملف `.env`:**

```env
CLERK_ISSUER=https://your-app.clerk.accounts.dev   # رابط Frontend API تبع Clerk
CLERK_JWT_KEY=                                     # اختياري: المفتاح العام (PEM) بدل جلب JWKS
FRONTEND_URL=http://localhost:3000                 # للـ CORS و Reverb وفحص azp
```

**2. لازم تضيف claims للـ session token** من لوحة Clerk (Sessions → Customize session token):

```json
{
  "email": "{{user.primary_email_address}}",
  "email_verified": "{{user.email_verified}}",
  "name": "{{user.full_name}}"
}
```

بدون `email` و `email_verified` ما بيقدر أي مستخدم يسجّل دخول لأول مرة، لأن الربط بيصير بالإيميل المؤكَّد فقط.

**3. المدير الأول:**

```bash
# بملف .env
FIRST_MANAGER_EMAIL=boss@example.com
FIRST_MANAGER_NAME="اسم المدير"

docker compose up -d   # بيتعمل تلقائياً عند التشغيل
```

أو مباشرة بأمر، بدون ما تعدّل `.env` (ما في كلمة سر، الدخول عبر Clerk):

```bash
docker compose exec app php artisan app:create-admin boss@example.com --name="اسم المدير"
```

الـ seeders كمان بتضيف الإعدادات الابتدائية (§4.7) وأسباب الإلغاء الخمسة مرة وحدة، وما بتكتب فوق أي شي عدّله المدير بعدين.

بعدها المدير بيضيف باقي المستخدمين من شاشة المستخدمين (إيميل + دور). أول ما يسجّل المستخدم دخول بـ Clerk بنفس الإيميل (بعد تأكيده)، حسابه بينربط تلقائياً.

**ردود الخطأ:** كلها بالشكل `{ message, code, errors?, context? }` والرسالة بالعربي. القائمة الكاملة للأكواد بـ `ErrorCode` بملف [docs/openapi.yaml](docs/openapi.yaml)، أهمها:

| الحالة | الكود |
|---|---|
| 401 | `UNAUTHENTICATED`: لا يوجد توكن أو التوكن غير صالح |
| 403 | `ACCOUNT_NOT_AUTHORIZED`: الإيميل مش بالقائمة أو غير مؤكَّد |
| 403 | `ACCOUNT_INACTIVE`: الحساب موقوف (بيتفحص بكل طلب) |
| 403 | `FORBIDDEN`: الإجراء للمدير بس |
| 404 | `NOT_FOUND` |
| 409 | رفض عمل برمز ثابت، مثل `CAPTAIN_LIMIT_REACHED` و `SELF_DEACTIVATION`، ومعه `context` أحياناً |
| 422 | `VALIDATION_FAILED` مع `errors` لكل حقل |

كل رد فيه الهيدر `X-Server-Time` بوقت السيرفر.

**البث المباشر:** القنوات الخاصة بتتحقق بنفس التوكن عن طريق `POST /broadcasting/auth`.

### الاتصال بقاعدة البيانات من جهازك

لبرامج مثل TablePlus أو HeidiSQL أو DBeaver:

| | |
|---|---|
| Host | `127.0.0.1` |
| Port | `3307` |
| Database | `delivery` |
| Username | `delivery` |
| Password | `secret` |

### أوامر مفيدة

```bash
# تشغيل / إيقاف
docker compose up -d
docker compose down              # البيانات بتضل محفوظة
docker compose down -v           # ⚠️ بيمسح قاعدة البيانات و Redis

# حالة الحاويات واللوغز
docker compose ps
docker compose logs -f app
docker compose logs -f queue

# بعد أي تعديل على الباك إند (الـ migrations الجديدة بتشتغل تلقائياً عند البدء)
docker compose up -d --build

# أوامر Artisan على الكود الحي (خدمة dev)
docker compose run --rm dev php artisan migrate
docker compose run --rm dev php artisan migrate:fresh --seed
docker compose run --rm dev php artisan tinker
docker compose run --rm dev php artisan test

# Composer (على مجلد المشروع، وبعدها --build)
docker compose run --rm dev composer require vendor/package

# الدخول لشِل الحاوية
docker compose exec app bash

# إعادة البناء بعد تعديل Dockerfile أو الإضافات
docker compose up -d --build
```

### Postman

الـ collection والبيئتين بـ [docs/postman/](docs/postman/). استوردهم بـ Postman (Import ← الملفات الثلاثة).

- **الدخول:** ما في endpoint دخول بالـ API (الدخول عبر Clerk). الطلبين «دخول كمدير» و«دخول كموظف» بياخدوا توكن من Clerk Backend API وبيحفظوه بالبيئة تلقائياً. بيحتاجوا بالبيئة:
  - `clerk_secret_key`: مفتاح `sk_test_...` تبع **development instance**
  - `admin_clerk_user_id` و `staff_clerk_user_id`: مستخدمين بـ Clerk، إيميلهم مؤكَّد ومضاف بالنظام (المدير بـ `app:create-admin`، والموظف من شاشة المستخدمين)
  - بالإنتاج: حط `admin_session_id` / `staff_session_id` من جلسة حقيقية، لأنو Clerk ما بيسمح ينعمل session من الـ Backend API هناك
- **التشغيل بـ Newman:** حط `CLERK_SECRET_KEY` و `POSTMAN_ADMIN_CLERK_USER_ID` و `POSTMAN_STAFF_CLERK_USER_ID` بـ `.env` (ما بينرفعوا)، وبعدين:

```bash
composer postman                                     # كل الـ collection
composer postman -- --folder "سيناريوهات القبول"      # السيناريوهات بس
```

بدون `CLERK_SECRET_KEY` بيشتغل مجلد «النظام» بس. الـ collection بيتولّد من `docs/postman/build.mjs` (`npm run postman:build`).

### الاختبارات وأدوات الجودة

الاختبارات بتشتغل جوا Docker على قاعدة MySQL منفصلة اسمها `delivery_testing`، وما بتلمس قاعدة التطوير أبداً (الـ tests بترفض تشتغل على أي قاعدة اسمها ما بينتهي بـ `_testing`):

```bash
docker compose run --rm dev php artisan test
vendor/bin/pint                                # التنسيق
vendor/bin/phpstan analyse --memory-limit=1G   # التحليل الثابت (Larastan)
```

> لا تشغّل `config:cache` ولا `optimize` بخدمة `dev`: بيكتب `bootstrap/cache/config.php` بالمجلد، فالاختبارات بتتجاهل `phpunit.xml` وبتقرا `delivery` وبترفض تشتغل. الحل: `docker compose run --rm dev php artisan config:clear`.

> إذا كان volume تبع MySQL قديم (قبل ما ينضاف `docker/mysql/init`)، أنشئ قاعدة الاختبار مرة وحدة:
> ```bash
> docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' < docker/mysql/init/01-testing-database.sql
> ```

بعد تعديل كود الـ queue jobs لازم تعيد تشغيل الـ worker:

```bash
docker compose restart queue
```

### تخصيص الإعدادات

`docker-compose.yml` بيقرأ هالمتغيرات (من ملف `.env` أو من البيئة)، وإلها قيم افتراضية:

| المتغير | الافتراضي | الوصف |
|---|---|---|
| `APP_PORT` | `8000` | منفذ الموقع |
| `FORWARD_DB_PORT` | `3307` | منفذ MySQL على جهازك |
| `FORWARD_REDIS_PORT` | `6380` | منفذ Redis على جهازك |
| `FORWARD_REVERB_PORT` | `8080` | منفذ Reverb (WebSocket) على جهازك |
| `DB_DATABASE` | `delivery` | اسم قاعدة البيانات |
| `DB_USERNAME` | `delivery` | مستخدم قاعدة البيانات |
| `DB_PASSWORD` | `secret` | كلمة السر |
| `DB_ROOT_PASSWORD` | `root` | كلمة سر root |

داخل الدوكر، إعدادات الاتصال (`DB_HOST=mysql`، `REDIS_HOST=redis`، `CACHE_STORE`، `QUEUE_CONNECTION`، `SESSION_DRIVER`) بتنضبط من `docker-compose.yml` وبتتغلّب على قيم `.env`. يعني نفس ملف `.env` بيشتغل محلياً (SQLite) وبالدوكر (MySQL + Redis) بدون تعديل.

> ⚠️ كلمات السر الافتراضية للتطوير فقط. على سيرفر حقيقي غيّرها.

### بنية ملفات الدوكر

```
Dockerfile               # بيلد متعدد المراحل: Composer ← Vite ← PHP-FPM
docker-compose.yml       # تعريف الخدمات
.dockerignore
docker/
├── entrypoint.sh        # تجهيز التطبيق عند تشغيل الحاوية
├── nginx/default.conf   # إعدادات Nginx
└── php/php.ini          # إعدادات PHP و OPcache
```

مجلد المشروع مربوط (bind mount) جوا الحاويات، فأي تعديل بالكود بيبيّن مباشرة بدون إعادة بناء.

### حل المشاكل

**المنفذ مستخدم (`port is already allocated`)**
غيّر المنفذ بملف `.env`، مثلاً `APP_PORT=8080`، وبعدين `docker compose up -d`.

**`entrypoint.sh: not found` أو `bad interpreter` على ويندوز**
الملف صار نهايات أسطره CRLF. `.gitattributes` بيجبر ملفات `.sh` تكون LF، فرجّع نسخة الملف من git وأعد البناء:
```bash
rm docker/entrypoint.sh
git checkout -- docker/entrypoint.sh
docker compose up -d --build
```

**مشاكل صلاحيات على `storage/` أو `bootstrap/cache`**
```bash
docker compose exec app chown -R www-data:www-data storage bootstrap/cache
```

**البيلد وقف بنص التنزيل (`unexpected EOF`)**
مشكلة إنترنت، أعد تشغيل `docker compose up -d --build`. الطبقات يلي نزلت محفوظة بالكاش وما بتنزل من جديد.

---

## التشغيل بدون دوكر (محلياً)

بيحتاج PHP 8.3 و Composer و Node.js:

```bash
composer setup     # install + .env + key + migrate + npm build
composer dev
```

بالوضع المحلي المشروع بيستخدم SQLite بشكل افتراضي (`database/database.sqlite`).
