# قائمة فحص النشر الأول

لمسؤول السيرفر: امشِ عليها بالترتيب وعلّم كل بند. الشرح الكامل في [DEPLOY.md](DEPLOY.md).

الأوامر كلها من مجلد المستودع على السيرفر. للاختصار:

```bash
alias dc='docker compose -f docker-compose.prod.yml'
```

`DOMAIN` في الأوامر = دومين العميل الفعلي.

---

## 1. قبل النشر

### السيرفر
- [ ] Linux عليه Docker Engine وCompose v2: `docker compose version`.
- [ ] 2 GB RAM على الأقل: `free -h`.
- [ ] Docker يبدأ مع السيرفر: `sudo systemctl enable docker`.
- [ ] جدار الحماية يفتح 80 و443 فقط، مع منفذ SSH.

### DNS
- [ ] سجل `A` للدومين يشير لـ IP السيرفر: `dig +short DOMAIN` يرجع IP السيرفر.

### Clerk (نسخة الإنتاج)
- [ ] نسخة Production منشأة في لوحة Clerk على دومين العميل.
- [ ] سجلات DNS التي تطلبها Clerk مضافة (CNAME)، وحالتها في اللوحة «Verified».
- [ ] بين يديك من لوحة نسخة الإنتاج:
  - `CLERK_ISSUER`
  - `CLERK_JWT_KEY`
  - `CLERK_SECRET_KEY`
  - مفاتيح الواجهة.

### المستودعان
- [ ] مستنسخان جنب بعض: `delivery-system` و`delivery-frontend`.
- [ ] في مستودع الواجهة ملف `.env.production` فيه قيم `NEXT_PUBLIC_*`، والـ `REVERB_APP_KEY` نفسه الذي سيكون في `.env` هنا (DEPLOY.md، «ما تحتاجه الواجهة»).

### ملف `.env`
- [ ] `cp .env.production.example .env`، وكل قيمة فارغة مملوءة.
- [ ] `DOMAIN` و`APP_URL` و`FRONTEND_URL` على الدومين نفسه:
  - `FRONTEND_URL=https://DOMAIN`، بلا `/` في الآخر.
- [ ] `APP_KEY` من `echo "base64:$(openssl rand -base64 32)"`. يُحفظ في مكان آمن، ولا يتغيّر بعدها أبدًا.
- [ ] كلمات سر طويلة وعشوائية (`openssl rand -base64 24`):
  - `DB_PASSWORD` و`DB_ROOT_PASSWORD`.
  - `REVERB_APP_KEY` و`REVERB_APP_SECRET` (`openssl rand -hex 16`).
- [ ] `LETSENCRYPT_EMAIL` إيميل يُقرأ (تنبيهات الشهادة).
- [ ] `FIRST_MANAGER_EMAIL` هو إيميل المدير الذي سيسجّل الدخول في Clerk.
- [ ] `APP_DEBUG=false`.
- [ ] الملف غير قابل للقراءة لغير صاحبه: `chmod 600 .env`.

---

## 2. النشر

- [ ] `chmod +x deploy.sh && ./deploy.sh --no-pull`.
- [ ] انتهى بسطر `OK: https://DOMAIN/api/v1/health`.

إن توقف، السبب في رسالته أو في `dc logs --tail=100 app nginx`.

---

## 3. الفحص بعد النشر

### الخدمات
- [ ] `dc ps`: كلها `Up`، و`mysql` و`redis` بحالة `healthy`:
  - `app`
  - `realtime`
  - `queue`
  - `scheduler`
  - `reverb`
  - `nginx`
  - `certbot`
  - `frontend`
  - `mysql`
  - `redis`
- [ ] لا migration معلّقة: `dc exec app php artisan migrate:status | grep -c Pending` يرجع `0`.
- [ ] الوضع إنتاج: `dc exec app php artisan about --only=environment` يبيّن `production` و`Debug Mode OFF`.

### HTTPS والحماية
- [ ] `curl -i https://DOMAIN/api/v1/health`:
  - يرجع `200`.
  - والهيدر `X-Server-Time` بإزاحة `+03:00`.
- [ ] `curl -I http://DOMAIN/` يرجع `301` إلى `https://`.
- [ ] الشهادة من Let's Encrypt لا المؤقتة: `curl -vI https://DOMAIN 2>&1 | grep issuer` فيها `Let's Encrypt`.
- [ ] الهيدرز: `curl -sI https://DOMAIN/api/v1/health` فيها:
  - `Strict-Transport-Security`
  - `X-Frame-Options`
  - `X-Content-Type-Options`
  - `Referrer-Policy`
  - `Permissions-Policy`
- [ ] nginx لا يكشف إصداره: سطر `Server:` يقول `nginx` فقط.
- [ ] **من جهاز خارج السيرفر،** المنافذ الداخلية مغلقة:
  - `nc -zv DOMAIN 3306`: يفشل.
  - `nc -zv DOMAIN 6379`: يفشل.
  - `nc -zv DOMAIN 8080`: يفشل.
- [ ] تجديد الشهادة يعمل: `dc run --rm --entrypoint certbot certbot renew --dry-run` ينجح.

### التوثيق
- [ ] `https://DOMAIN/docs` يفتح ويعرض العقد.
- [ ] الصفحة تحمل هيدر `Content-Security-Policy`.

### تسجيل الدخول والمستخدمين
- [ ] المدير الأول يسجّل الدخول من `https://DOMAIN` بإيميل `FIRST_MANAGER_EMAIL`، ويرى كل الشاشات.
- [ ] المدير يضيف موظفًا من شاشة المستخدمين.
- [ ] الموظف يسجّل الدخول، ولا يرى شاشات المدير:
  - الحسابات
  - التقارير
  - الإحصائيات
  - السجل
  - الإعدادات
  - المستخدمون

### التشغيل اليومي (جهازان، مدير وموظف)
- [ ] **التحديث اللحظي:**
  - في أدوات المطوّر، اتصال `wss://DOMAIN/app/...` بحالة `101`.
  - طلب يُنشأ من الجهاز الأول يظهر على الثاني خلال أقل من ثانيتين.
- [ ] **الصوت:** طلب بلا كابتن من الجهاز الأول يرنّ على الثاني، ولا يرنّ على الأول.
- [ ] **دورة طلب كاملة:**
  - إسناد لكابتن.
  - طباعة الفاتورة.
  - «تم التوصيل».
- [ ] **الحسابات:** دفعة للكابتن تُنقص رصيده.
- [ ] **تصدير Excel:** تقرير يُنزَّل باسمه (`report-orders-….xlsx`)، ويُفتح من اليمين لليسار.
- [ ] **سجل النشاط:** يعرض أسماء الكباتن والعناوين، لا أرقامها.
- [ ] **شعار المكتب:**
  - يُرفع من الإعدادات.
  - يظهر على الفاتورة.
  - يبقى بعد `./deploy.sh --no-pull`.

### الصمود
- [ ] **إعادة تشغيل السيرفر:** بعد `sudo reboot`:
  - كل الخدمات ترجع وحدها (`dc ps`).
  - `https://DOMAIN/api/v1/health` يرجع `200`.
  - البيانات كما هي.
- [ ] **النسخ الاحتياطي:** خدمة شركة السيرفر تشمل volume `delivery_mysql-data` و`delivery_storage`، وموعد أول نسخة معروف.

---

## 4. التسليم

- [ ] `.env` محفوظ نسخة منه في مكان آمن خارج السيرفر، وخاصة `APP_KEY` وكلمات سر قاعدة البيانات.
- [ ] المستودع على GitHub خاص (private).
- [ ] المدير يعرف:
  - كيف يضيف المستخدمين ويوقفهم.
  - أن الحذف غير موجود: الإيقاف والإلغاء بدلًا منه.

**عند التحديث لاحقًا:** `./deploy.sh`، ثم أعد فحص البنود الأربعة الأولى من «الخدمات» و«HTTPS والحماية».
