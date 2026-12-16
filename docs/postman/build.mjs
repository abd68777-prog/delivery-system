// Builds the Postman collection and environments in docs/postman/.
//
//   npm run postman:build
//
// Add every new endpoint here (and in docs/openapi.yaml), then rebuild.
// tests/Feature/PostmanCollectionTest.php fails if an API route is missing.

import { writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));

// ─────────────────────────────── helpers ───────────────────────────────

/** A function's body (between its first "{" and last "}") as Postman script lines. */
function script(fn) {
    const source = fn.toString();
    const lines = source.slice(source.indexOf('{') + 1, source.lastIndexOf('}')).split('\n');

    while (lines.length && !lines[0].trim()) lines.shift();
    while (lines.length && !lines[lines.length - 1].trim()) lines.pop();

    const indent = Math.min(...lines.filter((l) => l.trim()).map((l) => l.match(/^ */)[0].length));

    return lines.map((l) => l.slice(indent));
}

function events({ pre, test } = {}) {
    const list = [];
    if (pre) list.push({ listen: 'prerequest', script: { type: 'text/javascript', exec: script(pre) } });
    if (test) list.push({ listen: 'test', script: { type: 'text/javascript', exec: script(test) } });

    return list;
}

function url(base, path, query = []) {
    const segments = path.replace(/^\//, '').split('/');
    const raw = `${base}/${segments.join('/')}` + (query.some((q) => !q.disabled) ? '?' + query.filter((q) => !q.disabled).map((q) => `${q.key}=${q.value}`).join('&') : '');

    return { raw, host: [base], path: segments, ...(query.length ? { query } : {}) };
}

/**
 * A request to our API.
 *
 * @param {string} name   Arabic, = the summary in docs/openapi.yaml
 * @param {string} method
 * @param {string} path   e.g. /api/v1/users/{{user_id}}
 */
function api(name, method, path, { body, form, files, auth, test, pre, description, query } = {}) {
    const header = [{ key: 'Accept', value: 'application/json' }];
    const request = { method, header, url: url('{{base_url}}', path, query) };

    if (description) request.description = description;
    if (auth) request.auth = auth;

    if (body !== undefined) {
        header.push({ key: 'Content-Type', value: 'application/json' });
        request.body = { mode: 'raw', raw: JSON.stringify(body, null, 2), options: { raw: { language: 'json' } } };
    }

    if (form) {
        request.body = { mode: 'urlencoded', urlencoded: Object.entries(form).map(([key, value]) => ({ key, value })) };
    }

    // multipart/form-data; src is relative to the repo root (Newman runs with --working-dir).
    if (files) {
        request.body = { mode: 'formdata', formdata: Object.entries(files).map(([key, src]) => ({ key, type: 'file', src })) };
    }

    return { name, event: events({ pre, test }), request };
}

const noAuth = { type: 'noauth' };
const bearer = (variable) => ({ type: 'bearer', bearer: [{ key: 'token', value: `{{${variable}}}`, type: 'string' }] });

const folder = (name, item, description) => ({ name, ...(description ? { description } : {}), item });

// ─────────────────────────────── sign in (Clerk) ───────────────────────────────
//
// There is no login endpoint in our API: sign-in is through Clerk.
// These requests get a Clerk session token from Clerk's Backend API:
//   1. POST /sessions {user_id}            (development instances only)
//   2. POST /sessions/{id}/tokens          (a JWT valid for an hour)
// In production, put a real session id in admin_session_id / staff_session_id
// and step 1 is skipped.

function signIn(name, role) {
    const pre = new Function(`
        const role = '${role}';
        const secret = pm.environment.get('clerk_secret_key');
        pm.test('clerk_secret_key is set in the environment', () => pm.expect(secret, 'Set CLERK_SECRET_KEY (development instance)').to.be.a('string').and.not.empty);

        // A session id already set (production) is reused; otherwise create one.
        if (!pm.environment.get(role + '_session_id')) {
            const userId = pm.environment.get(role + '_clerk_user_id');
            pm.test(role + '_clerk_user_id is set in the environment', () => pm.expect(userId).to.be.a('string').and.not.empty);

            pm.sendRequest({
                url: pm.environment.get('clerk_api_url') + '/sessions',
                method: 'POST',
                header: { Authorization: 'Bearer ' + secret, 'Content-Type': 'application/json' },
                body: { mode: 'raw', raw: JSON.stringify({ user_id: userId }) },
            }, (err, res) => {
                pm.test('Clerk created a session for the ' + role, () => {
                    pm.expect(err).to.equal(null);
                    pm.expect(res.code).to.equal(200);
                });
                if (!err && res.code === 200) {
                    pm.environment.set(role + '_session_id', res.json().id);
                }
            });
        }
    `);

    const test = new Function(`
        const role = '${role}';
        pm.test('Clerk returned a session token', () => {
            pm.response.to.have.status(200);
            pm.expect(pm.response.json().jwt).to.be.a('string');
        });
        const jwt = pm.response.json().jwt;
        pm.environment.set(role + '_token', jwt);
        pm.environment.set('token', jwt);
    `);

    return {
        name,
        event: events({ pre, test }),
        request: {
            method: 'POST',
            description: 'Gets a Clerk session token (1 hour) and saves it as {{' + role + '_token}} and {{token}}. Not an API endpoint of ours.',
            header: [{ key: 'Content-Type', value: 'application/json' }],
            auth: bearer('clerk_secret_key'),
            body: { mode: 'raw', raw: JSON.stringify({ expires_in_seconds: 3600 }, null, 2), options: { raw: { language: 'json' } } },
            url: url('{{clerk_api_url}}', `/sessions/{{${role}_session_id}}/tokens`),
        },
    };
}

// ─────────────────────────────── shared tests ───────────────────────────────

const expectStatus = (status) => new Function(`pm.test('status ${status}', () => pm.response.to.have.status(${status}));`);

const expectError = (status, code) => new Function(`
    pm.test('status ${status}', () => pm.response.to.have.status(${status}));
    pm.test('code ${code}', () => pm.expect(pm.response.json().code).to.equal('${code}'));
`);

// Runs after every request of the collection.
const collectionTest = function () {
    const isClerk = pm.request.url.getHost().includes('clerk');
    const status = pm.response.code;
    const isJson = (pm.response.headers.get('Content-Type') || '').includes('json');

    if (!isClerk && status !== 204 && isJson) {
        const path = pm.request.url.getPath();
        const body = pm.response.json();

        if (status >= 400) {
            pm.test('[all] an error has message and code', () => {
                pm.expect(body).to.have.property('message');
                pm.expect(body).to.have.property('code');
            });
        } else if (path.endsWith('/me')) {
            pm.test('[all] /me is flat with permissions', () => {
                pm.expect(body).to.have.property('id');
                pm.expect(body.permissions).to.be.an('array');
            });
        } else if (!path.includes('/broadcasting/')) {
            pm.test('[all] a success has data', () => pm.expect(body).to.have.property('data'));
        }
    }
};

// ─────────────────────────────── requests ───────────────────────────────

const auth = folder('المصادقة', [
    signIn('دخول كمدير', 'admin'),
    signIn('دخول كموظف', 'staff'),

    api('المستخدم الحالي', 'GET', '/api/v1/me', {
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.environment.set('me_id', pm.response.json().id);
        },
    }),

    api('مصادقة القنوات الخاصة لـ Reverb', 'POST', '/broadcasting/auth', {
        form: { socket_id: '1234.5678', channel_name: 'private-user.{{me_id}}' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('has auth', () => pm.expect(pm.response.json().auth).to.be.a('string'));
        },
    }),
], 'الدخول عبر Clerk: «دخول كمدير» و«دخول كموظف» يحفظان التوكن في البيئة تلقائيًا.');

const system = folder('النظام', [
    api('فحص عمل الخادم', 'GET', '/api/v1/health', {
        auth: noAuth,
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('status ok', () => pm.expect(pm.response.json().data.status).to.equal('ok'));
            pm.test('database, cache and queue checked', () => pm.expect(pm.response.json().data.checks).to.include({ database: 'ok', cache: 'ok', queue: 'ok' }));
            pm.test('disk usage in numbers', () => pm.expect(pm.response.json().data.checks.disk.used_percent).to.be.within(0, 100));
            pm.test('never cached', () => pm.expect(pm.response.headers.get('Cache-Control')).to.include('no-store'));
        },
        description: 'عام بلا توكن. يفحص قاعدة البيانات والكاش والطابور؛ أي خدمة معطّلة = 503 SERVICE_UNAVAILABLE برسالة تسمّيها. و`checks.disk` أرقام استعمال القرص للمراقبة.',
    }),
]);

const users = folder('المستخدمون', [
    api('قائمة المستخدمين', 'GET', '/api/v1/users', {
        auth: bearer('admin_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('a list', () => pm.expect(pm.response.json().data).to.be.an('array'));
        },
    }),

    api('إضافة مستخدم', 'POST', '/api/v1/users', {
        auth: bearer('admin_token'),
        description: 'لا كلمة مرور: المستخدم يدخل عبر Clerk بهذا الإيميل.',
        body: { email: 'staff.{{$timestamp}}@example.com', role: 'staff', name: 'سامر الموظف' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('not signed in yet', () => pm.expect(pm.response.json().data.has_signed_in).to.equal(false));
            pm.environment.set('user_id', pm.response.json().data.id);
        },
    }),

    api('تعديل الاسم والدور', 'PUT', '/api/v1/users/{{user_id}}', {
        auth: bearer('admin_token'),
        body: { role: 'staff', name: 'سامر' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('name changed', () => pm.expect(pm.response.json().data.name).to.equal('سامر'));
        },
    }),

    api('إيقاف حساب', 'POST', '/api/v1/users/{{user_id}}/deactivate', {
        auth: bearer('admin_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('inactive', () => pm.expect(pm.response.json().data.is_active).to.equal(false));
        },
    }),

    api('إعادة تفعيل حساب', 'POST', '/api/v1/users/{{user_id}}/activate', {
        auth: bearer('admin_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('active', () => pm.expect(pm.response.json().data.is_active).to.equal(true));
        },
    }),
]);

const settings = folder('الإعدادات', [
    api('الإعدادات التشغيلية اللازمة للدورين', 'GET', '/api/v1/settings/public', {
        description: 'للمدير والموظف: الأجرة الافتراضية والمدد والصوت واسم المكتب وشعاره، دون الحصة.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('no office share', () => pm.expect(pm.response.json().data).to.not.have.property('default_office_share'));
            pm.test('the office logo for every role', () => pm.expect(pm.response.json().data).to.have.property('office_logo_url'));
        },
    }),

    api('كل الإعدادات (§4.7)', 'GET', '/api/v1/settings', {
        auth: bearer('admin_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('amounts are integers', () => pm.expect(Number.isInteger(pm.response.json().data.default_fee)).to.equal(true));
            pm.test('office share: fixed amount or percentage of the fee', () => {
                const data = pm.response.json().data;
                pm.expect(['fixed', 'percent']).to.include(data.office_share_mode);
                pm.expect(data.office_share_percent).to.be.within(0, 100);
            });
        },
    }),

    api('تعديل الإعدادات', 'PUT', '/api/v1/settings', {
        auth: bearer('admin_token'),
        description: 'كل حقل اختياري؛ يُغيَّر ما يُرسل فقط ويُسجَّل. يسري على الطلبات الجديدة فقط. حصة المكتب نسبةً من الأجرة: office_share_mode = percent مع office_share_percent (مثل 10).',
        body: { office_name: 'مكتب التوصيل', office_phone: '0112345678', max_open_orders_per_captain: 2, work_day_start: '06:00', waiting_alert_minutes: 10 },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('saved', () => pm.expect(pm.response.json().data.office_name).to.equal('مكتب التوصيل'));
        },
    }),

    api('رفع شعار المكتب', 'POST', '/api/v1/settings/logo', {
        auth: bearer('admin_token'),
        description: 'PNG أو JPG حتى 2MB. في Postman اختر الملف من حقل logo (المثال: docs/postman/fixtures/logo.png).',
        files: { logo: 'docs/postman/fixtures/logo.png' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('has a logo url', () => pm.expect(pm.response.json().data.office_logo_url).to.be.a('string'));
        },
    }),

    api('أسباب الإلغاء', 'GET', '/api/v1/cancel-reasons', {
        description: 'الفعّالة فقط افتراضيًا (قائمة الاختيار). active_only=false للمدير يعرض المعطّلة أيضًا.',
        query: [{ key: 'active_only', value: 'true' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('active only', () => pm.response.json().data.forEach((reason) => pm.expect(reason.is_active).to.equal(true)));
            const first = pm.response.json().data[0];
            if (first) pm.environment.set('active_cancel_reason_id', first.id);
        },
    }),

    api('إضافة سبب إلغاء', 'POST', '/api/v1/cancel-reasons', {
        auth: bearer('admin_token'),
        body: { text: 'العنوان غير واضح {{$timestamp}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.environment.set('cancel_reason_id', pm.response.json().data.id);
        },
    }),

    api('تعديل سبب إلغاء أو تفعيله/تعطيله', 'PUT', '/api/v1/cancel-reasons/{{cancel_reason_id}}', {
        auth: bearer('admin_token'),
        description: 'لا حذف: is_active=false يخفيه من قائمة الاختيار ويبقيه على الطلبات القديمة.',
        body: { text: 'العنوان غير واضح {{$timestamp}}', is_active: false },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('inactive', () => pm.expect(pm.response.json().data.is_active).to.equal(false));
        },
    }),

    api('إضافة منطقة', 'POST', '/api/v1/areas', {
        auth: bearer('admin_token'),
        description: 'الاسم لا يتكرر (422). المنطقة تُختار لكل عنوان، وعليها تُحسب إحصائية المناطق.',
        body: { name: 'المزة {{$timestamp}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('active', () => pm.expect(pm.response.json().data.is_active).to.equal(true));
            pm.environment.set('area_id', pm.response.json().data.id);
        },
    }),

    api('المناطق', 'GET', '/api/v1/areas', {
        description: 'الفعّالة فقط افتراضيًا (قائمة الاختيار)، بترتيب الاسم. active_only=false للمدير يعرض الموقوفة أيضًا.',
        query: [{ key: 'active_only', value: 'true' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('has the new area', () => pm.expect(pm.response.json().data.map((area) => area.id)).to.include(pm.environment.get('area_id')));
        },
    }),

    api('تعديل منطقة أو تفعيلها/إيقافها', 'PUT', '/api/v1/areas/{{area_id}}', {
        auth: bearer('admin_token'),
        description: 'لا حذف: is_active=false يخفيها من قائمة الاختيار ويبقيها على العناوين والطلبات القديمة.',
        body: { name: 'المزة {{$timestamp}}', is_active: true },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('still active', () => pm.expect(pm.response.json().data.is_active).to.equal(true));
        },
    }),
]);

const customers = folder('الزبائن', [
    api('إضافة زبون', 'POST', '/api/v1/customers', {
        description: 'الموبايل بأي صيغة (+963 / 00963 / 09…) ويُحفظ 09…. رقم مسجّل = 409 MOBILE_TAKEN.',
        pre() {
            // A new mobile each run, so the request can be sent again.
            pm.environment.set('customer_mobile', '0944' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0'));
        },
        body: { name: 'أبو أحمد', mobile: '{{customer_mobile}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('mobile normalized', () => pm.expect(pm.response.json().data.mobile).to.match(/^09\d{8}$/));
            pm.environment.set('customer_id', pm.response.json().data.id);
        },
    }),

    api('البحث عن زبون برقم الموبايل (شاشة الطلب الجديد)', 'GET', '/api/v1/customers/lookup', {
        description: 'زبون موجود = 200 مع عناوينه الظاهرة (آخر استخدام أولًا)؛ رقم جديد = 404 CUSTOMER_NOT_FOUND مع context.normalized_mobile.',
        query: [{ key: 'mobile', value: '{{customer_mobile}}' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('the same customer', () => pm.expect(pm.response.json().data.id).to.equal(pm.environment.get('customer_id')));
            pm.test('with addresses', () => pm.expect(pm.response.json().data.addresses).to.be.an('array'));
        },
    }),

    api('قائمة الزبائن مع بحث بالاسم أو الرقم', 'GET', '/api/v1/customers', {
        query: [{ key: 'q', value: 'أحمد' }, { key: 'page', value: '1' }, { key: 'per_page', value: '25' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('paginated', () => pm.expect(pm.response.json().meta).to.include.keys('current_page', 'total'));
        },
    }),

    api('ملف الزبون', 'GET', '/api/v1/customers/{{customer_id}}', {
        query: [{ key: 'include_hidden_addresses', value: 'false' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('has orders_count', () => pm.expect(pm.response.json().data.orders_count).to.be.a('number'));
        },
    }),

    api('إضافة عنوان للزبون', 'POST', '/api/v1/customers/{{customer_id}}/addresses', {
        description: 'area_id منطقة فعّالة من GET /areas (اختياري).',
        body: { label: 'بيت', text: 'المزة، جانب الجامع الكبير، بناية 4، طابق 3', area_id: '{{area_id}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('visible', () => pm.expect(pm.response.json().data.is_hidden).to.equal(false));
            pm.test('in the area', () => pm.expect(pm.response.json().data.area.id).to.equal(pm.environment.get('area_id')));
            pm.environment.set('address_id', pm.response.json().data.id);
        },
    }),

    api('تعديل عنوان', 'PUT', '/api/v1/addresses/{{address_id}}', {
        body: { label: 'بيت', text: 'المزة فيلات، بناية 4، طابق 3' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('edited', () => pm.expect(pm.response.json().data.text).to.include('فيلات'));
        },
    }),

    api('إخفاء عنوان', 'POST', '/api/v1/addresses/{{address_id}}/hide', {
        description: 'يُخفى من الاختيار ولا يُحذف، ويبقى على الطلبات القديمة.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('hidden', () => pm.expect(pm.response.json().data.is_hidden).to.equal(true));
        },
    }),

    api('تعديل الزبون', 'PUT', '/api/v1/customers/{{customer_id}}', {
        description: 'لا يغيّر الطلبات القديمة ولا فواتيرها (الطلب يحمل نسخة).',
        body: { name: 'أبو أحمد الحلبي', mobile: '{{customer_mobile}}' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('renamed', () => pm.expect(pm.response.json().data.name).to.equal('أبو أحمد الحلبي'));
        },
    }),
], 'للدورين. الإضافة تحفظ {{customer_id}} و{{customer_mobile}} و{{address_id}} للطلبات التالية.');

const captains = folder('الكباتن', [
    api('قائمة الكباتن مع حالتهم', 'GET', '/api/v1/captains', {
        query: [{ key: 'q', value: '', disabled: true }, { key: 'include_inactive', value: 'true', disabled: true }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('each has a status', () => pm.response.json().data.forEach((c) => pm.expect(c.status).to.be.oneOf(['available', 'busy', 'full', 'absent', 'inactive'])));
        },
    }),

    api('قائمة اختيار الكابتن للإسناد', 'GET', '/api/v1/captains/selectable', {
        description: 'المتاحون بالدور (queue_position)، ثم المشغولون، ثم الممتلئون مقفلين. بلا الغائبين والموقوفين.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const captains = pm.response.json().data;
            pm.test('no absent or inactive', () => captains.forEach((c) => pm.expect(c.status).to.be.oneOf(['available', 'busy', 'full'])));
            pm.test('available numbered 1, 2, 3...', () => captains.filter((c) => c.status === 'available').forEach((c, i) => pm.expect(c.queue_position).to.equal(i + 1)));
        },
    }),

    api('إضافة كابتن', 'POST', '/api/v1/captains', {
        auth: bearer('admin_token'),
        description: 'للمدير. الكابتن الجديد حاضر ومتاح مباشرة. رقم مسجّل = 409 CAPTAIN_MOBILE_TAKEN.',
        pre() {
            pm.environment.set('captain_mobile', '0933' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0'));
        },
        body: { name: 'أحمد الكابتن', mobile: '{{captain_mobile}}', notes: 'دراجة نارية' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('available', () => pm.expect(pm.response.json().data.status).to.equal('available'));
            pm.environment.set('captain_id', pm.response.json().data.id);
        },
    }),

    api('ملف الكابتن', 'GET', '/api/v1/captains/{{captain_id}}', {
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('open orders and absences', () => pm.expect(pm.response.json().data).to.include.keys('open_orders', 'absences'));
        },
    }),

    api('تعديل كابتن', 'PUT', '/api/v1/captains/{{captain_id}}', {
        auth: bearer('admin_token'),
        body: { name: 'أحمد', mobile: '{{captain_mobile}}', notes: 'سيارة' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('edited', () => pm.expect(pm.response.json().data.notes).to.equal('سيارة'));
        },
    }),

    api('تسجيل «غائب اليوم»', 'POST', '/api/v1/captains/{{captain_id}}/absent', {
        description: 'للدورين. ليوم العمل الحالي، ويعود حاضرًا مع 06:00 التالية. مع طلب مفتوح = 409 CAPTAIN_HAS_OPEN_ORDER.',
        body: { note: 'مريض' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('absent', () => pm.expect(pm.response.json().data.status).to.equal('absent'));
            pm.test('with the note', () => pm.expect(pm.response.json().data.absence.note).to.equal('مريض'));
        },
    }),

    api('تسجيل «حضر» لكابتن غائب', 'POST', '/api/v1/captains/{{captain_id}}/present', {
        description: 'يعود متاحًا، ويبقى الغياب مسجّلًا مع وقت عودته.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('available', () => pm.expect(pm.response.json().data.status).to.equal('available'));
            pm.test('returned_at recorded', () => pm.expect(pm.response.json().data.absence.returned_at).to.be.a('string'));
        },
    }),

    api('إيقاف كابتن', 'POST', '/api/v1/captains/{{captain_id}}/deactivate', {
        auth: bearer('admin_token'),
        description: 'فقط إن لم يكن معه طلب مفتوح؛ وإلا 409 CAPTAIN_HAS_OPEN_ORDER.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('inactive', () => pm.expect(pm.response.json().data.status).to.equal('inactive'));
        },
    }),

    api('إعادة تفعيل كابتن موقوف', 'POST', '/api/v1/captains/{{captain_id}}/activate', {
        auth: bearer('admin_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('active', () => pm.expect(pm.response.json().data.is_active).to.equal(true));
        },
    }),
], 'القراءة للدورين، والإضافة والتعديل والإيقاف للمدير. لا حذف.');

const orders = folder('الطلبات', [
    api('إضافة عنوان للزبون', 'POST', '/api/v1/customers/{{customer_id}}/addresses', {
        description: 'عنوان ظاهر للطلب (عنوان فولدر الزبائن أُخفي هناك).',
        body: { label: 'شغل', text: 'الشعلان، بناية 2، طابق 1', area_id: '{{area_id}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.environment.set('order_address_id', pm.response.json().data.id);
        },
    }),

    api('إنشاء طلب', 'POST', '/api/v1/orders', {
        description: 'client_uuid يُولَّد مرة لكل نموذج: إعادة الإرسال به تعيد الطلب نفسه بـ 200. بلا captain_id يدخل قائمة الانتظار.',
        pre() {
            pm.environment.set('order_client_uuid', pm.variables.replaceIn('{{$guid}}'));
        },
        body: {
            client_uuid: '{{order_client_uuid}}',
            customer_id: '{{customer_id}}',
            address_id: '{{order_address_id}}',
            body: '- 2 كيلو بندورة\n- ربطة خبز',
            notes: 'الباب الخلفي',
        },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            const order = pm.response.json().data;
            pm.test('waiting', () => pm.expect(order.status).to.equal('NEW'));
            pm.test('server number', () => pm.expect(order.number).to.be.a('number'));
            pm.environment.set('order_id', order.id);
            pm.environment.set('order_number', order.number);
            pm.environment.set('order_updated_at', order.updated_at);
        },
    }),

    api('جدول الطلبات مع الفلاتر', 'GET', '/api/v1/orders', {
        description: 'الأحدث أولًا. status يتكرر لأكثر من حالة، وfrom/to أيام عمل (06:00).',
        query: [{ key: 'status[]', value: 'NEW' }, { key: 'status[]', value: 'CAPTAIN_WITH' }, { key: 'per_page', value: '25' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const list = pm.response.json();
            pm.test('paginated', () => pm.expect(list.meta).to.have.property('total'));
            pm.test('only the filtered statuses', () => list.data.forEach((o) => pm.expect(['NEW', 'CAPTAIN_WITH']).to.include(o.status)));
        },
    }),

    api('تفاصيل الطلب', 'GET', '/api/v1/orders/{{order_id}}', {
        auth: bearer('staff_token'),
        description: 'كل البيانات وسجل الحالات وactions. office_share للمدير وحده.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const detail = pm.response.json().data;
            pm.test('has actions', () => pm.expect(detail.actions).to.have.property('assign'));
            pm.test('no office share for staff', () => pm.expect(detail).to.not.have.property('office_share'));
            pm.environment.set('order_updated_at', detail.updated_at);
        },
    }),

    api('البحث السريع برقم الطلب أو رقم الموبايل', 'GET', '/api/v1/search', {
        description: 'برقم الطلب.',
        query: [{ key: 'q', value: '{{order_number}}' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('finds the order', () => pm.expect(pm.response.json().data.orders.map((o) => o.number)).to.include(pm.environment.get('order_number')));
        },
    }),

    api('البحث السريع برقم الطلب أو رقم الموبايل', 'GET', '/api/v1/search', {
        description: 'برقم موبايل الزبون: الزبون وآخر طلباته.',
        query: [{ key: 'q', value: '{{customer_mobile}}' }],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('finds the customer', () => pm.expect(pm.response.json().data.customers.length).to.equal(1));
        },
    }),

    api('حالة لوحة التشغيل كاملة في طلب واحد', 'GET', '/api/v1/dashboard', {
        description: 'اللوحة الرئيسية: قائمة الانتظار (الأقدم أولًا)، والكباتن (متاحون بالدور، مشغولون، غائبون)، وعدادات يوم العمل من 06:00. هو نفسه الاستدعاء كل 30 ثانية عند انقطاع التحديث اللحظي.',
        test() {
            const board = pm.response.json().data;
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('the new order is in the queue', () => pm.expect(board.queue.map((o) => o.id)).to.include(Number(pm.environment.get('order_id'))));
            pm.test('captains grouped', () => pm.expect(board.captains).to.have.all.keys('available', 'busy', 'absent'));
            pm.test('counts for every status', () => pm.expect(board.today_counts).to.have.all.keys('NEW', 'CAPTAIN_WITH', 'DELIVERED', 'CANCELLED'));
            pm.test('no balance on the board', () => pm.expect(board.captains.available.every((c) => !('balance' in c))).to.be.true);
        },
    }),

    api('إسناد كابتن لطلب في قائمة الانتظار (NEW → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{order_id}}/assign', {
        description: 'الكابتن المشغول يحتاج confirm_busy=true. الممتلئ 409 CAPTAIN_LIMIT_REACHED، والطلب يبقى في الانتظار.',
        body: { captain_id: '{{captain_id}}', confirm_busy: true },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('with the captain', () => pm.expect(pm.response.json().data.status).to.equal('CAPTAIN_WITH'));
        },
    }),

    api('إضافة كابتن', 'POST', '/api/v1/captains', {
        auth: bearer('admin_token'),
        description: 'كابتن ثانٍ للتبديل.',
        pre() {
            pm.environment.set('captain2_mobile', '0933' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0'));
        },
        body: { name: 'سامر الكابتن', mobile: '{{captain2_mobile}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.environment.set('captain2_id', pm.response.json().data.id);
        },
    }),

    api('تبديل الكابتن (CAPTAIN_WITH → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{order_id}}/reassign', {
        description: 'القواعد نفسها للكابتن الجديد، والسابق يعود متاحًا إن لم يبقَ معه طلب.',
        body: { captain_id: '{{captain2_id}}', confirm_busy: true },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('the new captain', () => pm.expect(pm.response.json().data.captain.id).to.equal(pm.environment.get('captain2_id')));
        },
    }),

    api('سحب الكابتن دون بديل (CAPTAIN_WITH → NEW)', 'POST', '/api/v1/orders/{{order_id}}/unassign', {
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const order = pm.response.json().data;
            pm.test('waiting again', () => pm.expect(order.status).to.equal('NEW'));
            pm.test('the waiting alert counts from now (queued_at)', () => {
                pm.expect(order.queued_at).to.be.a('string');
                pm.expect(order.alerts.waiting_minutes).to.equal(0);
                pm.expect(order.alerts.is_waiting_alert).to.equal(false);
            });
            pm.environment.set('order_updated_at', order.updated_at);
        },
    }),

    api('تعديل الطلب (النص، العنوان، الملاحظات، الأجرة)', 'PATCH', '/api/v1/orders/{{order_id}}', {
        description: 'الحقول المتغيّرة فقط مع updated_at من آخر استجابة. needs_reprint إن كان مع كابتن.',
        body: { updated_at: '{{order_updated_at}}', notes: 'الطابق الثالث، الباب اليسار', fee: 200 },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const edited = pm.response.json();
            pm.test('fee modified', () => pm.expect(edited.data.fee_modified).to.equal(true));
            pm.test('needs_reprint is sent', () => pm.expect(edited.meta.needs_reprint).to.be.a('boolean'));
            pm.environment.set('stale_updated_at', pm.environment.get('order_updated_at'));
            pm.environment.set('order_updated_at', edited.data.updated_at);
        },
    }),

    api('تعديل الطلب (النص، العنوان، الملاحظات، الأجرة)', 'PATCH', '/api/v1/orders/{{order_id}}', {
        description: 'سيناريو: updated_at قديم (الطلب عُدّل بعده) = 409 STALE_ORDER ولا يُحفظ شيء.',
        pre() {
            // The previous edit is in the same second as the read: send a value one minute older.
            const old = new Date(Date.parse(pm.environment.get('stale_updated_at')) - 60000).toISOString();
            pm.environment.set('stale_updated_at', old);
        },
        body: { updated_at: '{{stale_updated_at}}', body: 'نص من جهاز آخر' },
        test() {
            pm.test('status 409', () => pm.response.to.have.status(409));
            pm.test('STALE_ORDER', () => pm.expect(pm.response.json().code).to.equal('STALE_ORDER'));
        },
    }),

    api('تعديل حصة المكتب على طلب بعينه', 'PATCH', '/api/v1/orders/{{order_id}}/office-share', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده، بين صفر والأجرة.',
        body: { office_share: 50, updated_at: '{{order_updated_at}}' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const shared = pm.response.json().data;
            pm.test('share modified', () => pm.expect(shared.share_modified).to.equal(true));
            pm.environment.set('order_updated_at', shared.updated_at);
        },
    }),

    api('إسناد كابتن لطلب في قائمة الانتظار (NEW → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{order_id}}/assign', {
        description: 'إسناد ثانٍ تمهيدًا لتم التوصيل.',
        body: { captain_id: '{{captain2_id}}', confirm_busy: true },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
        },
    }),

    api('بيانات الفاتورة الحرارية 80mm', 'GET', '/api/v1/orders/{{order_id}}/invoice', {
        auth: bearer('staff_token'),
        description: 'للدورين، والطلب مع كابتنه. بيانات الزبون من نسخة الطلب، وwhatsapp_url بنص «طلب #N». الـ PDF يُولَّد في المتصفح.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const invoice = pm.response.json().data;
            pm.test('first copy', () => pm.expect(invoice.is_duplicate).to.equal(false));
            pm.test('order number', () => pm.expect(invoice.order_number).to.equal(pm.environment.get('order_number')));
            pm.test('whatsapp link', () => pm.expect(invoice.whatsapp_url).to.match(/^https:\/\/wa\.me\/963\d{9}\?text=/));
        },
    }),

    api('تسجيل طباعة أو تنزيل PDF', 'POST', '/api/v1/orders/{{order_id}}/prints', {
        auth: bearer('staff_token'),
        description: 'أول طباعة أو PDF هي الأصل.',
        body: { type: 'print' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('original', () => pm.expect(pm.response.json().data.is_duplicate).to.equal(false));
        },
    }),

    api('تسجيل طباعة أو تنزيل PDF', 'POST', '/api/v1/orders/{{order_id}}/prints', {
        auth: bearer('staff_token'),
        description: 'كل ما بعد الأولى من أي نوع «نسخة مكررة».',
        body: { type: 'pdf' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('duplicate', () => pm.expect(pm.response.json().data.is_duplicate).to.equal(true));
        },
    }),

    api('تم التوصيل (CAPTAIN_WITH → DELIVERED)', 'POST', '/api/v1/orders/{{order_id}}/deliver', {
        auth: bearer('staff_token'),
        description: 'للدورين. closed_at من ساعة الخادم، والكابتن يتحرّر إن لم يبقَ معه طلب.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const delivered = pm.response.json().data;
            pm.test('delivered', () => pm.expect(delivered.status).to.equal('DELIVERED'));
            pm.test('closed now', () => pm.expect(delivered.closed_at).to.be.a('string'));
        },
    }),

    api('إعادة فتح طلب مُوصل (DELIVERED → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{order_id}}/reopen', {
        auth: bearer('admin_token'),
        description: 'للمدير. يعود مع الكابتن نفسه. المقفل بدفعة = 409 ORDER_LOCKED، والكابتن الموقوف = 409 CAPTAIN_INACTIVE.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const reopened = pm.response.json().data;
            pm.test('with the captain again', () => pm.expect(reopened.status).to.equal('CAPTAIN_WITH'));
            pm.test('not closed', () => pm.expect(reopened.closed_at).to.equal(null));
        },
    }),

    api('إلغاء طلب (NEW / CAPTAIN_WITH → CANCELLED)', 'POST', '/api/v1/orders/{{order_id}}/cancel', {
        auth: bearer('admin_token'),
        description: 'سيناريو: سبب معطّل (عُطّل في فولدر الإعدادات) = 422 على cancel_reason_id.',
        body: { cancel_reason_id: '{{cancel_reason_id}}' },
        test() {
            pm.test('status 422', () => pm.response.to.have.status(422));
            pm.test('reason error', () => pm.expect(pm.response.json().errors).to.have.property('cancel_reason_id'));
        },
    }),

    api('إلغاء طلب (NEW / CAPTAIN_WITH → CANCELLED)', 'POST', '/api/v1/orders/{{order_id}}/cancel', {
        auth: bearer('admin_token'),
        description: 'للمدير. السبب من الأسباب الفعّالة مع ملاحظة اختيارية، ويتحرر الكابتن.',
        body: { cancel_reason_id: '{{active_cancel_reason_id}}', cancel_note: 'اتصل الزبون وألغى' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const cancelled = pm.response.json().data;
            pm.test('cancelled', () => pm.expect(cancelled.status).to.equal('CANCELLED'));
            pm.test('with its reason', () => pm.expect(cancelled.cancel_reason.id).to.equal(pm.environment.get('active_cancel_reason_id')));
        },
    }),
], 'إنشاء الطلب وتعديله والإسناد والتبديل والسحب والفاتورة والطباعة وتم التوصيل، ثم إعادة الفتح والإلغاء للمدير. العنوان من عناوين الزبون الظاهرة.');

const accounting = folder('المحاسبة', [
    api('ملخص حساب كل الكباتن', 'GET', '/api/v1/accounting/captains', {
        auth: bearer('admin_token'),
        description: 'للمدير. الرصيد = حصص المكتب من «تم التوصيل» − الدفعات غير الملغاة، يُحسب ولا يُخزَّن. الموقوف يظهر ما دام عليه رصيد.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const accounts = pm.response.json().data;
            pm.test('balance = due - paid', () => accounts.forEach((a) => pm.expect(a.balance).to.equal(a.total_due - a.total_paid)));
        },
    }),

    api('حساب كابتن مع سجل الدفعات', 'GET', '/api/v1/accounting/captains/{{captain_id}}', {
        auth: bearer('admin_token'),
        description: 'الأرقام نفسها، والدفعة المقترحة (الرصيد كاملًا)، وسجل الدفعات الأحدث أولًا والملغاة مشطوبة.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const account = pm.response.json().data;
            pm.test('suggested = balance', () => pm.expect(account.suggested_payment).to.equal(Math.max(account.balance, 0)));
            pm.test('has payments', () => pm.expect(account.payments).to.be.an('array'));
        },
    }),

    api('تسجيل دفعة من الكابتن', 'POST', '/api/v1/accounting/captains/{{captain_id}}/payments', {
        auth: bearer('admin_token'),
        description: 'المبلغ من 1 حتى الرصيد. تقفل كل طلبات الكابتن «تم التوصيل» قبلها. client_uuid يُولَّد مرة لكل نموذج.',
        body: { client_uuid: '{{payment_client_uuid}}', amount: '{{payment_amount}}', note: 'دفعة نهاية اليوم' },
        pre() {
            pm.environment.set('payment_client_uuid', pm.variables.replaceIn('{{$guid}}'));
            pm.sendRequest({
                url: pm.environment.get('base_url') + '/api/v1/accounting/captains/' + pm.environment.get('captain_id'),
                header: { Authorization: 'Bearer ' + pm.environment.get('admin_token'), Accept: 'application/json' },
            }, (err, res) => {
                const due = res.json().data.suggested_payment;
                pm.environment.set('payment_due', due);
                pm.environment.set('payment_amount', Math.max(due, 1));
            });
        },
        test() {
            if (Number(pm.environment.get('payment_due')) > 0) {
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.test('paid in full', () => pm.expect(pm.response.json().data.balance).to.equal(0));
            } else {
                pm.test('nothing due: 409', () => pm.response.to.have.status(409));
                pm.test('PAYMENT_EXCEEDS_BALANCE', () => pm.expect(pm.response.json().code).to.equal('PAYMENT_EXCEEDS_BALANCE'));
            }
        },
    }),

    api('تسجيل دفعة من الكابتن', 'POST', '/api/v1/accounting/captains/{{captain_id}}/payments', {
        auth: bearer('admin_token'),
        description: 'إعادة المحاولة بنفس client_uuid: 200 بحالة الحساب نفسها، بلا خصم ثانٍ (إن كانت الأولى قد سُجّلت).',
        body: { client_uuid: '{{payment_client_uuid}}', amount: '{{payment_amount}}' },
        test() {
            if (Number(pm.environment.get('payment_due')) > 0) {
                pm.test('status 200 (not paid again)', () => pm.response.to.have.status(200));
                pm.test('balance unchanged', () => pm.expect(pm.response.json().data.balance).to.equal(0));
            } else {
                pm.test('still 409', () => pm.response.to.have.status(409));
            }
        },
    }),

    api('إلغاء آخر دفعة سُجّلت خطأ', 'POST', '/api/v1/accounting/captains/{{captain_id}}/payments/cancel-last', {
        auth: bearer('admin_token'),
        description: 'payment_id = آخر دفعة تعرضها الشاشة. تنفتح طلباتها ويعود الرصيد، وتبقى مشطوبة بالسجل.',
        body: { payment_id: '{{last_payment_id}}', reason: 'سُجّل المبلغ خطأ' },
        pre() {
            pm.sendRequest({
                url: pm.environment.get('base_url') + '/api/v1/accounting/captains/' + pm.environment.get('captain_id'),
                header: { Authorization: 'Bearer ' + pm.environment.get('admin_token'), Accept: 'application/json' },
            }, (err, res) => {
                const active = res.json().data.payments.filter((p) => !p.is_cancelled);
                // No active payment: an id that is not one, so the API answers NO_PAYMENT_TO_CANCEL.
                pm.environment.set('payment_to_cancel_exists', active.length > 0);
                pm.environment.set('last_payment_id', active.length ? active[0].id : 2147483647);
            });
        },
        test() {
            if (pm.environment.get('payment_to_cancel_exists')) {
                pm.test('status 200', () => pm.response.to.have.status(200));
                const cancelled = pm.response.json().data.payments.find((p) => p.id === Number(pm.environment.get('last_payment_id')));
                pm.test('struck through', () => pm.expect(cancelled.is_cancelled).to.equal(true));
            } else {
                pm.test('nothing to cancel: 409', () => pm.response.to.have.status(409));
                pm.test('NO_PAYMENT_TO_CANCEL', () => pm.expect(pm.response.json().code).to.equal('NO_PAYMENT_TO_CANCEL'));
            }
        },
    }),

    api('إلغاء آخر دفعة سُجّلت خطأ', 'POST', '/api/v1/accounting/captains/{{captain_id}}/payments/cancel-last', {
        auth: bearer('admin_token'),
        description: 'ضغطة مزدوجة: نفس payment_id مرة ثانية = 409 (PAYMENT_NOT_LAST أو NO_PAYMENT_TO_CANCEL)، ولا تُلغى دفعة أخرى.',
        body: { payment_id: '{{last_payment_id}}', reason: 'سُجّل المبلغ خطأ' },
        test() {
            pm.test('status 409', () => pm.response.to.have.status(409));
            pm.test('nothing else cancelled', () => pm.expect(['PAYMENT_NOT_LAST', 'NO_PAYMENT_TO_CANCEL']).to.include(pm.response.json().code));
        },
    }),
], 'للمدير فقط. الموظف 403 (سيناريو 3).');

const activityLogs = folder('سجل العمليات', [
    api('سجل العمليات (قراءة فقط)', 'GET', '/api/v1/activity-logs', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده، الأحدث أولًا. الفلاتر: order_number، user_id، entity_type، event، from/to (أيام عمل تبدأ 06:00). غير المفعّلة هنا معطّلة؛ فعّلها من Params.',
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
            { key: 'order_number', value: '1042', disabled: true },
            { key: 'user_id', value: '{{user_id}}', disabled: true },
            { key: 'entity_type', value: 'user', disabled: true },
            { key: 'event', value: 'deactivated', disabled: true },
            { key: 'page', value: '1' },
            { key: 'per_page', value: '25' },
        ],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const body = pm.response.json();
            pm.test('paginated', () => pm.expect(body.meta).to.include.keys('current_page', 'per_page', 'total', 'last_page'));
            pm.test('times have the office offset', () => body.data.forEach((line) => pm.expect(line.created_at).to.match(/[+-]\d{2}:\d{2}$/)));
            pm.test('each change has an Arabic label', () => body.data.forEach((line) => line.changes.forEach((change) => {
                pm.expect(change).to.have.all.keys('field', 'label', 'before', 'after', 'before_text', 'after_text');
                pm.expect(change.label).to.match(/[؀-ۿ]/);
            })));
            // An id field (captain, address, reason...) carries its text from the moment it was logged.
            pm.test('id fields are named', () => body.data.forEach((line) => line.changes
                .filter((change) => ['captain_id', 'address_id', 'customer_id', 'created_by'].includes(change.field) && change.after !== null)
                .forEach((change) => pm.expect(change.after_text).to.be.a('string').and.not.empty)));
        },
    }),
]);

const stats = folder('الإحصائيات', [
    api('إحصائيات الفترة مقارنة بالفترة السابقة', 'GET', '/api/v1/stats', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده. الافتراضي آخر 30 يوم عمل. الطلبات والمبالغ مع الفترة السابقة، ومنحنى يومي، وساعات الذروة، وأكثر الزبائن طلبًا، والمناطق، والكباتن، والزبائن الجدد.',
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
        ],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const stats = pm.response.json().data;
            pm.test('every work day of the period', () => pm.expect(stats.daily).to.have.lengthOf(stats.period.days));
            pm.test('24 hours', () => pm.expect(stats.hourly).to.have.lengthOf(24));
            pm.test('amounts are whole numbers', () => [stats.orders, stats.orders.previous].forEach((orders) => {
                pm.expect(Number.isInteger(orders.fees_total)).to.equal(true);
                pm.expect(Number.isInteger(orders.office_share_total)).to.equal(true);
            }));
            pm.test('the daily counts add up to the total', () => pm.expect(stats.daily.reduce((sum, day) => sum + day.orders, 0)).to.equal(stats.orders.total));
            pm.test('every order not cancelled is in one area row', () => pm.expect(stats.areas.reduce((sum, row) => sum + row.orders, 0))
                .to.equal(stats.orders.total - stats.orders.cancelled));
        },
    }),
], 'صفحة إحصائيات المدير. للمدير فقط.');

const reports = folder('التقارير', [
    api('تقرير الطلبات حسب الفترة والكابتن', 'GET', '/api/v1/reports/orders', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده. الطلبات «تم التوصيل» لكل كابتن: العدد والأجور وحصة المكتب. from/to أيام عمل تبدأ 06:00 حسب وقت إنشاء الطلب؛ بلا فترة = كل الطلبات، وحصة المكتب عندها تساوي total_due في المحاسبة.',
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
            { key: 'captain_id', value: '{{captain_id}}', disabled: true },
        ],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const report = pm.response.json().data;
            pm.test('rows and totals', () => pm.expect(report).to.have.all.keys('rows', 'totals'));
            pm.test('amounts are whole numbers', () => [report.totals, ...report.rows].forEach((row) => {
                pm.expect(Number.isInteger(row.fees_total)).to.equal(true);
                pm.expect(Number.isInteger(row.office_share_total)).to.equal(true);
            }));
            pm.test('totals are the sum of the rows', () => pm.expect(report.totals.orders_count)
                .to.equal(report.rows.reduce((sum, row) => sum + row.orders_count, 0)));
        },
    }),
    api('تقرير الإلغاءات حسب السبب والفترة', 'GET', '/api/v1/reports/cancellations', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده. عدد الطلبات الملغاة لكل سبب، الأكثر أولًا. from/to أيام عمل تبدأ 06:00.',
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
        ],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const report = pm.response.json().data;
            pm.test('the cancelled order of the run is counted', () => pm.expect(report.total).to.be.above(0));
            pm.test('the most frequent first', () => report.rows.slice(1).forEach((row, i) => pm.expect(row.count).to.be.at.most(report.rows[i].count)));
        },
    }),
    api('تقرير الغياب لكل كابتن', 'GET', '/api/v1/reports/absences', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده. لكل كابتن غاب: عدد أيام الغياب وكل غياب بيومه وملاحظته ومن سجّله. from/to أيام عمل.',
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
            { key: 'captain_id', value: '{{captain_id}}', disabled: true },
        ],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const rows = pm.response.json().data;
            pm.test('the absence of the run is in it', () => pm.expect(rows.length).to.be.above(0));
            pm.test('absent_days counts the listed days', () => rows.forEach((row) => pm.expect(row.absent_days).to.equal(row.absences.length)));
            pm.test('each absence says who recorded it', () => rows.forEach((row) => row.absences.forEach((a) => pm.expect(a.recorded_by).to.have.all.keys('id', 'name'))));
        },
    }),
    api('سجل الدفعات حسب الفترة والكابتن', 'GET', '/api/v1/reports/payments', {
        auth: bearer('admin_token'),
        description: 'للمدير وحده. الدفعات الأحدث أولًا، والملغاة مع is_cancelled لتُعرض مشطوبة؛ total_active مجموع غير الملغاة. from/to أيام عمل حسب وقت القبض.',
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
            { key: 'captain_id', value: '{{captain_id}}', disabled: true },
        ],
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const report = pm.response.json().data;
            pm.test('total_active is the sum of the payments not cancelled', () => pm.expect(report.total_active)
                .to.equal(report.rows.filter((p) => !p.is_cancelled).reduce((sum, p) => sum + p.amount, 0)));
            pm.test('newest first', () => report.rows.slice(1).forEach((p, i) => pm.expect(p.id).to.be.below(report.rows[i].id)));
        },
    }),
    ...['orders', 'cancellations', 'absences', 'payments'].map((type) => api('تصدير Excel بالفلاتر المختارة نفسها', 'GET', '/api/v1/reports/{{report_type}}/export', {
        auth: bearer('admin_token'),
        pre: new Function(`pm.variables.set('report_type', '${type}');`),
        description: `ملف Excel لتقرير ${type} بالفلاتر نفسها (من اليمين لليسار، عناوين عربية، المبالغ أعداد صحيحة). في Postman: Send and Download.`,
        query: [
            { key: 'from', value: '2026-12-01', disabled: true },
            { key: 'to', value: '2026-12-31', disabled: true },
            ...(type === 'cancellations' ? [] : [{ key: 'captain_id', value: '{{captain_id}}', disabled: true }]),
        ],
        test: new Function(`
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('an xlsx file', () => pm.expect(pm.response.headers.get('Content-Type')).to.include('spreadsheetml.sheet'));
            pm.test('downloaded as report-${type}-...xlsx', () => pm.expect(pm.response.headers.get('Content-Disposition')).to.match(/attachment; filename=.?report-${type}-.+\.xlsx/));
        `),
    })),
]);

// ─────────────────────────────── acceptance scenarios ───────────────────────────────
// Run in order with the Collection Runner / Newman. Each one grows as its
// endpoints are built (orders, captains, accounting...).

// ── Acceptance scenarios 1, 2, 4 and 5 (each makes its own customer and
// captains, so it runs on its own after signing in). Variables start with s_.

const newMobile = (key, prefix) => new Function(`
    pm.environment.set('${key}', '${prefix}' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0'));
`);

const newUuid = (key) => new Function(`pm.environment.set('${key}', pm.variables.replaceIn('{{$guid}}'));`);

function scenarioCustomer(prefix) {
    return [
        api('إضافة زبون', 'POST', '/api/v1/customers', {
            auth: bearer('staff_token'),
            pre: newMobile(`${prefix}_mobile`, '0945'),
            body: { name: 'زبون السيناريو', mobile: `{{${prefix}_mobile}}` },
            test: new Function(`
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.environment.set('${prefix}_customer_id', pm.response.json().data.id);
            `),
        }),
        api('إضافة عنوان للزبون', 'POST', `/api/v1/customers/{{${prefix}_customer_id}}/addresses`, {
            auth: bearer('staff_token'),
            body: { text: 'المزة، بناية 7، طابق 2' },
            test: new Function(`
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.environment.set('${prefix}_address_id', pm.response.json().data.id);
            `),
        }),
    ];
}

function scenarioCaptain(key, name) {
    return api('إضافة كابتن', 'POST', '/api/v1/captains', {
        auth: bearer('admin_token'),
        pre: newMobile(`${key}_mobile`, '0934'),
        body: { name, mobile: `{{${key}_mobile}}` },
        test: new Function(`
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.environment.set('${key}', pm.response.json().data.id);
        `),
    });
}

/** A new order of the scenario's customer, optionally with a captain. */
function scenarioOrder(name, prefix, { captain, confirmBusy, save, test }) {
    const body = { client_uuid: `{{${prefix}_uuid}}`, customer_id: `{{${prefix}_customer_id}}`, address_id: `{{${prefix}_address_id}}`, body: 'ربطة خبز وكيلو لبن' };
    if (captain) body.captain_id = `{{${captain}}}`;
    if (confirmBusy) body.confirm_busy = true;

    return api(name, 'POST', '/api/v1/orders', {
        auth: bearer('staff_token'),
        pre: newUuid(`${prefix}_uuid`),
        body,
        test: test ?? new Function(`
            pm.test('status 201', () => pm.response.to.have.status(201));
            const order = pm.response.json().data;
            ${save ? `pm.environment.set('${save}', order.id); pm.environment.set('${save}_updated_at', order.updated_at);` : ''}
        `),
    });
}

const lifecycle = folder('1. دورة حياة الطلب كاملة', [
    signIn('دخول كمدير', 'admin'),
    signIn('دخول كموظف', 'staff'),
    api('البحث عن زبون برقم الموبايل (شاشة الطلب الجديد)', 'GET', '/api/v1/customers/lookup', {
        auth: bearer('staff_token'),
        description: 'رقم جديد = 404 CUSTOMER_NOT_FOUND، فتظهر خانة الاسم.',
        pre: newMobile('s1_mobile', '0945'),
        query: [{ key: 'mobile', value: '{{s1_mobile}}' }],
        test: expectError(404, 'CUSTOMER_NOT_FOUND'),
    }),
    api('إضافة زبون', 'POST', '/api/v1/customers', {
        auth: bearer('staff_token'),
        body: { name: 'أبو خالد', mobile: '{{s1_mobile}}' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.environment.set('s1_customer_id', pm.response.json().data.id);
        },
    }),
    api('إضافة عنوان للزبون', 'POST', '/api/v1/customers/{{s1_customer_id}}/addresses', {
        auth: bearer('staff_token'),
        body: { label: 'بيت', text: 'مشروع دمر، جزيرة 4، بناية 12' },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.environment.set('s1_address_id', pm.response.json().data.id);
        },
    }),
    scenarioCaptain('s1_captain_id', 'كابتن دورة الحياة'),
    scenarioOrder('إنشاء طلب', 's1', {
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            const order = pm.response.json().data;
            pm.test('NEW', () => pm.expect(order.status).to.equal('NEW'));
            pm.environment.set('s1_order_id', order.id);
        },
    }),
    api('إسناد كابتن لطلب في قائمة الانتظار (NEW → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{s1_order_id}}/assign', {
        auth: bearer('staff_token'),
        body: { captain_id: '{{s1_captain_id}}' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const order = pm.response.json().data;
            pm.test('CAPTAIN_WITH', () => pm.expect(order.status).to.equal('CAPTAIN_WITH'));
            pm.environment.set('s1_updated_at', order.updated_at);
        },
    }),
    api('تعديل الطلب (النص، العنوان، الملاحظات، الأجرة)', 'PATCH', '/api/v1/orders/{{s1_order_id}}', {
        auth: bearer('staff_token'),
        description: 'مكان أبعد: أجرة أعلى، فيأخذ الطلب إشارة «أجرة معدّلة».',
        body: { updated_at: '{{s1_updated_at}}', fee: 250 },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const order = pm.response.json().data;
            pm.test('fee_modified', () => pm.expect(order.fee_modified).to.equal(true));
            pm.test('fee 250', () => pm.expect(order.fee).to.equal(250));
        },
    }),
    api('تم التوصيل (CAPTAIN_WITH → DELIVERED)', 'POST', '/api/v1/orders/{{s1_order_id}}/deliver', {
        auth: bearer('staff_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const order = pm.response.json().data;
            pm.test('DELIVERED', () => pm.expect(order.status).to.equal('DELIVERED'));
            pm.environment.set('s1_updated_at', order.updated_at);
        },
    }),
    api('تعديل الطلب (النص، العنوان، الملاحظات، الأجرة)', 'PATCH', '/api/v1/orders/{{s1_order_id}}', {
        auth: bearer('staff_token'),
        description: 'بعد الإغلاق لا تعديل: 409 ORDER_FINAL.',
        body: { updated_at: '{{s1_updated_at}}', notes: 'تعديل بعد الإغلاق' },
        test: expectError(409, 'ORDER_FINAL'),
    }),
], 'موظف: زبون جديد (404) ← زبون وعنوان ← طلب NEW ← إسناد ← أجرة معدّلة ← تم التوصيل ← لا تعديل بعده (ORDER_FINAL).');

const captainLimit = folder('2. الحد الأقصى للكابتن', [
    signIn('دخول كمدير', 'admin'),
    signIn('دخول كموظف', 'staff'),
    api('الإعدادات التشغيلية اللازمة للدورين', 'GET', '/api/v1/settings/public', {
        auth: bearer('staff_token'),
        description: 'الحد 2 (عُيّن في فولدر الإعدادات، وهو القيمة الابتدائية).',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('limit 2', () => pm.expect(pm.response.json().data.max_open_orders_per_captain).to.equal(2));
        },
    }),
    ...scenarioCustomer('s2'),
    scenarioCaptain('s2_captain_id', 'كابتن الحد الأقصى'),
    scenarioOrder('إنشاء طلب', 's2', {
        captain: 's2_captain_id',
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('with the captain', () => pm.expect(pm.response.json().data.status).to.equal('CAPTAIN_WITH'));
        },
    }),
    scenarioOrder('إنشاء طلب', 's2', {
        captain: 's2_captain_id',
        test: expectError(409, 'CAPTAIN_BUSY_CONFIRM_REQUIRED'),
    }),
    scenarioOrder('إنشاء طلب', 's2', {
        captain: 's2_captain_id',
        confirmBusy: true,
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            pm.test('busy captain: the invoice goes on WhatsApp', () => pm.expect(pm.response.json().data.delivery_method).to.equal('whatsapp'));
        },
    }),
    scenarioOrder('إنشاء طلب', 's2', {
        captain: 's2_captain_id',
        confirmBusy: true,
        test: expectError(409, 'CAPTAIN_LIMIT_REACHED'),
    }),
], 'كابتن بحد 2: الأول يُقبل، الثاني يحتاج confirm_busy، الثالث 409 CAPTAIN_LIMIT_REACHED ولا يُحفظ.');

const accountingScenario = folder('4. المحاسبة وقفل الطلبات', [
    signIn('دخول كمدير', 'admin'),
    signIn('دخول كموظف', 'staff'),
    ...scenarioCustomer('s4'),
    scenarioCaptain('s4_captain_id', 'كابتن المحاسبة'),
    scenarioOrder('إنشاء طلب', 's4', { captain: 's4_captain_id', save: 's4_order_id' }),
    api('تعديل حصة المكتب على طلب بعينه', 'PATCH', '/api/v1/orders/{{s4_order_id}}/office-share', {
        auth: bearer('admin_token'),
        body: { office_share: 100, updated_at: '{{s4_order_id_updated_at}}' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
        },
    }),
    api('تم التوصيل (CAPTAIN_WITH → DELIVERED)', 'POST', '/api/v1/orders/{{s4_order_id}}/deliver', {
        auth: bearer('staff_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
        },
    }),
    api('تسجيل دفعة من الكابتن', 'POST', '/api/v1/accounting/captains/{{s4_captain_id}}/payments', {
        auth: bearer('admin_token'),
        description: 'دفعة جزئية 40 من 100: يبقى 60، ويُقفل الطلب المحسوب.',
        pre: newUuid('s4_payment_uuid'),
        body: { client_uuid: '{{s4_payment_uuid}}', amount: 40 },
        test() {
            pm.test('status 201', () => pm.response.to.have.status(201));
            const account = pm.response.json().data;
            pm.test('60 left', () => pm.expect(account.balance).to.equal(60));
            pm.environment.set('s4_payment_id', account.payments.find((p) => !p.is_cancelled).id);
        },
    }),
    api('إعادة فتح طلب مُوصل (DELIVERED → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{s4_order_id}}/reopen', {
        auth: bearer('admin_token'),
        description: 'الطلب محسوب في دفعة: 409 ORDER_LOCKED.',
        test: expectError(409, 'ORDER_LOCKED'),
    }),
    api('تسجيل دفعة من الكابتن', 'POST', '/api/v1/accounting/captains/{{s4_captain_id}}/payments', {
        auth: bearer('admin_token'),
        description: 'أكثر من الرصيد (60): 409 PAYMENT_EXCEEDS_BALANCE، فلا رصيد سالب.',
        pre: newUuid('s4_payment_uuid'),
        body: { client_uuid: '{{s4_payment_uuid}}', amount: 61 },
        test: expectError(409, 'PAYMENT_EXCEEDS_BALANCE'),
    }),
    api('إلغاء آخر دفعة سُجّلت خطأ', 'POST', '/api/v1/accounting/captains/{{s4_captain_id}}/payments/cancel-last', {
        auth: bearer('admin_token'),
        body: { payment_id: '{{s4_payment_id}}', reason: 'سُجّل المبلغ خطأ' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            const account = pm.response.json().data;
            pm.test('the balance is back', () => pm.expect(account.balance).to.equal(100));
            pm.test('kept struck through', () => pm.expect(account.payments.find((p) => p.id === Number(pm.environment.get('s4_payment_id'))).is_cancelled).to.equal(true));
        },
    }),
    api('إعادة فتح طلب مُوصل (DELIVERED → CAPTAIN_WITH)', 'POST', '/api/v1/orders/{{s4_order_id}}/reopen', {
        auth: bearer('admin_token'),
        description: 'بعد إلغاء الدفعة انفتح الطلب: إعادة الفتح تُقبل.',
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('with the captain again', () => pm.expect(pm.response.json().data.status).to.equal('CAPTAIN_WITH'));
        },
    }),
], 'حصة 100 ← دفعة 40 تقفل الطلب ← إعادة الفتح ORDER_LOCKED ← دفعة أكبر من الرصيد مرفوضة ← إلغاء آخر دفعة يفتح الطلب.');

const absenceScenario = folder('5. الغياب', [
    signIn('دخول كمدير', 'admin'),
    signIn('دخول كموظف', 'staff'),
    ...scenarioCustomer('s5'),
    scenarioCaptain('s5_captain_id', 'كابتن الغياب'),
    scenarioOrder('إنشاء طلب', 's5', { captain: 's5_captain_id', save: 's5_order_id' }),
    api('تسجيل «غائب اليوم»', 'POST', '/api/v1/captains/{{s5_captain_id}}/absent', {
        auth: bearer('staff_token'),
        description: 'معه طلب مفتوح: 409 CAPTAIN_HAS_OPEN_ORDER.',
        body: { note: 'مريض' },
        test: expectError(409, 'CAPTAIN_HAS_OPEN_ORDER'),
    }),
    api('تم التوصيل (CAPTAIN_WITH → DELIVERED)', 'POST', '/api/v1/orders/{{s5_order_id}}/deliver', {
        auth: bearer('staff_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
        },
    }),
    api('تسجيل «غائب اليوم»', 'POST', '/api/v1/captains/{{s5_captain_id}}/absent', {
        auth: bearer('staff_token'),
        body: { note: 'مريض' },
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('absent', () => pm.expect(pm.response.json().data.status).to.equal('absent'));
        },
    }),
    api('تسجيل «حضر» لكابتن غائب', 'POST', '/api/v1/captains/{{s5_captain_id}}/present', {
        auth: bearer('staff_token'),
        test() {
            pm.test('status 200', () => pm.response.to.have.status(200));
            pm.test('available again', () => pm.expect(pm.response.json().data.status).to.equal('available'));
        },
    }),
], 'غياب كابتن معه طلب مفتوح مرفوض ← بعد التوصيل: غياب ثم حضور.');

const scenarios = folder('سيناريوهات القبول', [
    lifecycle,
    captainLimit,
    folder('3. الصلاحيات', [
        signIn('دخول كمدير', 'admin'),
        signIn('دخول كموظف', 'staff'),
        api('الموظف: قائمة المستخدمين مرفوضة', 'GET', '/api/v1/users', {
            auth: bearer('staff_token'),
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: إضافة مستخدم مرفوضة', 'POST', '/api/v1/users', {
            auth: bearer('staff_token'),
            body: { email: 'blocked.{{$timestamp}}@example.com', role: 'staff' },
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('المدير: إضافة مستخدم مقبولة', 'POST', '/api/v1/users', {
            auth: bearer('admin_token'),
            body: { email: 'allowed.{{$timestamp}}@example.com', role: 'staff' },
            test() {
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.environment.set('user_id', pm.response.json().data.id);
            },
        }),
        api('الموظف: إيقاف حساب مرفوض', 'POST', '/api/v1/users/{{user_id}}/deactivate', {
            auth: bearer('staff_token'),
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: تعديل الإعدادات مرفوض', 'PUT', '/api/v1/settings', {
            auth: bearer('staff_token'),
            body: { default_fee: 1 },
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: إضافة سبب إلغاء مرفوضة', 'POST', '/api/v1/cancel-reasons', {
            auth: bearer('staff_token'),
            body: { text: 'سبب من الموظف' },
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: الإحصائيات مرفوضة', 'GET', '/api/v1/stats', {
            auth: bearer('staff_token'),
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: إضافة كابتن مرفوضة', 'POST', '/api/v1/captains', {
            auth: bearer('staff_token'),
            body: { name: 'كابتن', mobile: '0933000000' },
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: حسابات الكباتن مرفوضة', 'GET', '/api/v1/accounting/captains', {
            auth: bearer('staff_token'),
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: تسجيل دفعة مرفوض', 'POST', '/api/v1/accounting/captains/{{captain_id}}/payments', {
            auth: bearer('staff_token'),
            body: { client_uuid: '{{$guid}}', amount: 1 },
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: سجل العمليات مرفوض', 'GET', '/api/v1/activity-logs', {
            auth: bearer('staff_token'),
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: تقرير الطلبات مرفوض', 'GET', '/api/v1/reports/orders', {
            auth: bearer('staff_token'),
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: تصدير التقارير مرفوض', 'GET', '/api/v1/reports/{{report_type}}/export', {
            auth: bearer('staff_token'),
            pre() {
                pm.variables.set('report_type', 'payments');
            },
            test: expectError(403, 'FORBIDDEN'),
        }),
        api('الموظف: يقرأ الإعدادات التشغيلية', 'GET', '/api/v1/settings/public', {
            auth: bearer('staff_token'),
            test: expectStatus(200),
        }),
    ], 'بتوكن الموظف كل إجراءات المدير 403 FORBIDDEN. تُضاف الإلغاء وتعديل الحصة والمحاسبة والتقارير مع مهامها.'),
    folder('إعادة المحاولة بنفس client_uuid', [
        api('إنشاء زبون للطلب', 'POST', '/api/v1/customers', {
            pre() {
                pm.environment.set('customer_mobile', '0944' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0'));
            },
            body: { name: 'زبون إعادة المحاولة', mobile: '{{customer_mobile}}' },
            test() {
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.environment.set('order_customer_id', pm.response.json().data.id);
            },
        }),
        api('عنوان للطلب', 'POST', '/api/v1/customers/{{order_customer_id}}/addresses', {
            body: { text: 'الشعلان، بناية 2' },
            test() {
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.environment.set('order_address_id', pm.response.json().data.id);
            },
        }),
        api('الطلب الأول', 'POST', '/api/v1/orders', {
            pre() {
                pm.environment.set('order_client_uuid', pm.variables.replaceIn('{{$guid}}'));
            },
            body: { client_uuid: '{{order_client_uuid}}', customer_id: '{{order_customer_id}}', address_id: '{{order_address_id}}', body: 'طلب' },
            test() {
                pm.test('status 201', () => pm.response.to.have.status(201));
                pm.environment.set('order_id', pm.response.json().data.id);
            },
        }),
        api('إعادة الإرسال بنفس client_uuid', 'POST', '/api/v1/orders', {
            body: { client_uuid: '{{order_client_uuid}}', customer_id: '{{order_customer_id}}', address_id: '{{order_address_id}}', body: 'طلب' },
            test() {
                pm.test('status 200 (not created again)', () => pm.response.to.have.status(200));
                pm.test('the same order', () => pm.expect(pm.response.json().data.id).to.equal(pm.environment.get('order_id')));
            },
        }),
    ], 'انقطاع الشبكة أو ضغطة مزدوجة: الطلب لا يتكرر.'),
    accountingScenario,
    absenceScenario,
], 'تُشغَّل بالترتيب بعد باقي الفولدرات (Collection Runner أو npm run postman). كل سيناريو ينشئ زبونه وكباتنه.');

// ─────────────────────────────── write ───────────────────────────────

const collection = {
    info: {
        _postman_id: '7f3e2a10-5c4b-4d8e-9a61-2b0c3d4e5f60',
        name: 'Delivery System API v1',
        description: 'نظام إدارة طلبات التوصيل — العقد في docs/openapi.yaml. يُولَّد من docs/postman/build.mjs.',
        schema: 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
    },
    auth: bearer('token'),
    event: events({ test: collectionTest }),
    item: [system, auth, users, settings, customers, captains, orders, accounting, activityLogs, stats, reports, scenarios],
};

const secrets = ['clerk_secret_key', 'admin_clerk_user_id', 'staff_clerk_user_id', 'admin_session_id', 'staff_session_id', 'token', 'admin_token', 'staff_token'];
const saved = ['me_id', 'user_id', 'cancel_reason_id', 'active_cancel_reason_id', 'area_id', 'customer_id', 'customer_mobile', 'address_id', 'captain_id', 'captain_mobile', 'order_client_uuid', 'order_id', 'order_number', 'order_updated_at', 'order_customer_id', 'order_address_id', 'captain2_id', 'captain2_mobile',
    ...['s1', 's2', 's4', 's5'].flatMap((s) => [`${s}_mobile`, `${s}_customer_id`, `${s}_address_id`, `${s}_uuid`, `${s}_captain_id`, `${s}_captain_id_mobile`]),
    's1_order_id', 's1_updated_at', 's4_order_id', 's4_order_id_updated_at', 's4_payment_uuid', 's4_payment_id', 's5_order_id', 's5_order_id_updated_at'];

function environment(id, name, baseUrl) {
    return {
        id,
        name,
        values: [
            { key: 'base_url', value: baseUrl, type: 'default', enabled: true },
            { key: 'clerk_api_url', value: 'https://api.clerk.com/v1', type: 'default', enabled: true },
            ...secrets.map((key) => ({ key, value: '', type: 'secret', enabled: true })),
            ...saved.map((key) => ({ key, value: '', type: 'default', enabled: true })),
        ],
        _postman_variable_scope: 'environment',
    };
}

const write = (file, data) => writeFileSync(join(here, file), JSON.stringify(data, null, 2) + '\n');

write('delivery-system.postman_collection.json', collection);
write('local.postman_environment.json', environment('2c1d0e9f-8b7a-4c6d-9e5f-1a2b3c4d5e01', 'Local', 'http://localhost:8000'));
write('production.postman_environment.json', environment('2c1d0e9f-8b7a-4c6d-9e5f-1a2b3c4d5e02', 'Production', 'https://example.com'));

console.log('Postman collection and environments written to docs/postman/');
