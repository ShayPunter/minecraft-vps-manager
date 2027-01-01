import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { defineConfig, devices } from '@playwright/test';

const port = Number(process.env.E2E_PORT ?? 8795);
const baseURL = `http://127.0.0.1:${port}`;

// Env beats `.env` in Laravel: a throwaway SQLite file and nothing that reaches a real
// service. tests/e2e/serve.mjs resets the file and seeds it (E2ESeeder).
const appEnv = {
    E2E_PORT: String(port),
    APP_ENV: 'e2e',
    APP_NAME: 'Minecraft VPS Manager',
    APP_DEBUG: 'true',
    APP_URL: baseURL,
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: process.env.E2E_DB ?? join(tmpdir(), 'mvm-e2e', 'e2e.sqlite'),
    DB_URL: '',
    CACHE_STORE: 'database',
    QUEUE_CONNECTION: 'sync',
    SESSION_DRIVER: 'file',
    MAIL_MAILER: 'array',
    LOG_CHANNEL: 'single',
    INERTIA_SSR_ENABLED: 'false',
    // Check starting servers on every poll: the fake VPS boots on its first check.
    MVM_CHECK_INTERVAL: '0',
    // World storage (#5288): a local folder, emptied by serve.mjs.
    WORLD_STORAGE_FAKE_ROOT: join(tmpdir(), 'mvm-e2e', 'world-storage'),
    // Direct S3 uploads (#6093) in 5 MB parts (S3's minimum), so a small zip has several.
    MVM_S3_PART_MB: '5',
    // The upload form's browser limit (Cloudflare's 100 MB in production), small here so
    // upload-limits.spec can go over it with a small zip.
    MVM_BROWSER_UPLOAD_MAX_MB: '1',
};

// A real upload to an S3 test server, which is another origin (#7185): its own copy of the app
// with that storage. Only where the test server runs (CI, see ci.yml).
const s3Endpoint = process.env.MVM_S3_TEST_ENDPOINT;
const s3Port = port + 1;
const s3BaseURL = `http://127.0.0.1:${s3Port}`;
const s3Folder = join(tmpdir(), 'mvm-e2e-s3');
const s3Env = {
    ...appEnv,
    E2E_PORT: String(s3Port),
    APP_URL: s3BaseURL,
    DB_DATABASE: join(s3Folder, 'e2e.sqlite'),
    WORLD_STORAGE_FAKE_ROOT: join(s3Folder, 'world-storage'),
    MVM_E2E_REAL_STORAGE: 'true',
    WORLD_STORAGE_DRIVER: 's3',
    WORLD_STORAGE_ENDPOINT: s3Endpoint ?? '',
    WORLD_STORAGE_REGION: 'us-east-1',
    WORLD_STORAGE_BUCKET: process.env.MVM_S3_TEST_BUCKET ?? 'mvm-worlds',
    WORLD_STORAGE_PATH_STYLE: 'true',
    WORLD_STORAGE_USERNAME: 'mvm-test-key',
    WORLD_STORAGE_PASSWORD: 'mvm-test-secret',
};

const server = (url: string, env: Record<string, string>) => ({
    command: 'node tests/e2e/serve.mjs',
    url: `${url}/up`,
    timeout: 120_000,
    reuseExistingServer: false,
    env,
});

export default defineConfig({
    testDir: 'tests/e2e',
    fullyParallel: false,
    workers: 1,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
            testIgnore: '**/world-s3-upload.spec.ts',
        },
        ...(s3Endpoint
            ? [
                  {
                      name: 's3',
                      use: { ...devices['Desktop Chrome'], baseURL: s3BaseURL },
                      testMatch: '**/world-s3-upload.spec.ts',
                  },
              ]
            : []),
    ],
    webServer: [
        server(baseURL, appEnv),
        ...(s3Endpoint ? [server(s3BaseURL, s3Env)] : []),
    ],
});
