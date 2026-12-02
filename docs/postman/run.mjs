// Runs the Postman collection with Newman against the local environment.
//
//   composer postman            (or: npm run postman)
//   composer postman -- --folder "سيناريوهات القبول"
//
// Secrets never go into a committed file: they are read from the shell
// environment or .env and written to a temporary environment file that is
// deleted after the run.
//
//   CLERK_SECRET_KEY              sk_test_... of the Clerk DEVELOPMENT instance
//   POSTMAN_ADMIN_CLERK_USER_ID   user_... of a Clerk user added as admin (app:create-admin)
//   POSTMAN_STAFF_CLERK_USER_ID   user_... of a Clerk user added as staff
//   POSTMAN_BASE_URL              optional, default http://localhost:${APP_PORT:-8000}
//
// Without CLERK_SECRET_KEY only the public folder (النظام) runs.

import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');

function readDotEnv() {
    const file = join(root, '.env');
    if (!existsSync(file)) return {};

    return Object.fromEntries(
        readFileSync(file, 'utf8')
            .split(/\r?\n/)
            .map((line) => line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/))
            .filter(Boolean)
            .map(([, key, value]) => [key, value.replace(/^(['"])(.*)\1$/, '$2')]),
    );
}

const dotenv = readDotEnv();
const get = (key) => process.env[key] || dotenv[key] || '';

const overrides = {
    // Same port as the Docker nginx service (APP_PORT, default 8000).
    base_url: get('POSTMAN_BASE_URL') || `http://localhost:${get('APP_PORT') || 8000}`,
    clerk_secret_key: get('CLERK_SECRET_KEY'),
    admin_clerk_user_id: get('POSTMAN_ADMIN_CLERK_USER_ID'),
    staff_clerk_user_id: get('POSTMAN_STAFF_CLERK_USER_ID'),
};

const environment = JSON.parse(readFileSync(join(here, 'local.postman_environment.json'), 'utf8'));
for (const variable of environment.values) {
    if (overrides[variable.key]) variable.value = overrides[variable.key];
}

const args = process.argv.slice(2);

if (!overrides.clerk_secret_key && !args.includes('--folder')) {
    console.warn('CLERK_SECRET_KEY is not set: running only the public requests (folder "النظام").');
    console.warn('Set CLERK_SECRET_KEY, POSTMAN_ADMIN_CLERK_USER_ID and POSTMAN_STAFF_CLERK_USER_ID to run everything.\n');
    args.push('--folder', 'النظام');
}

const dir = mkdtempSync(join(tmpdir(), 'delivery-postman-'));
const envFile = join(dir, 'local.postman_environment.json');
writeFileSync(envFile, JSON.stringify(environment));

// On Windows npx is a .cmd, so it runs through the shell: quote arguments with spaces.
const shell = process.platform === 'win32';
const quote = (arg) => (shell && /\s/.test(arg) ? `"${arg}"` : arg);

try {
    const result = spawnSync(
        'npx',
        ['--yes', 'newman@6', 'run', join(here, 'delivery-system.postman_collection.json'), '-e', envFile, '--working-dir', root, '--reporters', 'cli', ...args].map(quote),
        { stdio: 'inherit', shell, cwd: root },
    );
    process.exitCode = result.status ?? 1;
} finally {
    rmSync(dir, { recursive: true, force: true });
}
