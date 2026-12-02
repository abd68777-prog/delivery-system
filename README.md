# Delivery System

نظام توصيل مبني على **Laravel 13** (PHP 8.3) مع **Sanctum** للمصادقة عبر الـ API.

---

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

افتح المشروع على: **http://localhost:8000**

عند أول تشغيل، سكربت الـ entrypoint بيعمل تلقائياً:

1. `composer install` إذا مجلد `vendor/` مش موجود
2. نسخ `.env.example` إلى `.env` إذا الملف مش موجود
3. توليد `APP_KEY` إذا كان فاضي
4. تشغيل الـ migrations على MySQL

### الخدمات

| الخدمة | الوظيفة | المنفذ على جهازك |
|---|---|---|
| `app` | PHP-FPM 8.3 (التطبيق) | — |
| `nginx` | سيرفر الويب | `8000` |
| `mysql` | قاعدة البيانات MySQL 8.4 | `3307` |
| `redis` | الكاش والطوابير والجلسات | `6380` |
| `queue` | `php artisan queue:work` | — |
| `scheduler` | `php artisan schedule:work` | — |

> المنافذ `3307` و `6380` مختارة عشان ما تتعارض مع MySQL أو Redis شغّالين محلياً (مثلاً Laragon).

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

# أوامر Artisan
docker compose exec app php artisan migrate
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app php artisan tinker
docker compose exec app php artisan test

# Composer
docker compose exec app composer require vendor/package

# الدخول لشِل الحاوية
docker compose exec app bash

# إعادة البناء بعد تعديل Dockerfile أو الإضافات
docker compose up -d --build
```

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
