import fs from 'node:fs';
import path from 'node:path';

// Allowlisted backend runtime environment variables (never dump arbitrary CI/build env vars).
const ALLOWED_KEYS = [
  'APP_NAME',
  'APP_URL',
  'APP_ENV',
  'APP_DEBUG',
  'DB_HOST',
  'DB_PORT',
  'DB_NAME',
  'DB_USER',
  'DB_PASS',
  'DB_CHARSET',
  'DATABASE_URL',
  'ENCRYPTION_KEY',
  'JWT_SECRET',
  'SMTP_HOST',
  'SMTP_PORT',
  'SMTP_USERNAME',
  'SMTP_PASSWORD',
  'SMTP_ENCRYPTION',
  'SMTP_FROM_EMAIL',
  'SMTP_FROM_NAME',
  'SUPPORT_EMAIL',
  'STRIPE_PUBLISHABLE_KEY',
  'STRIPE_SECRET_KEY',
  'STRIPE_WEBHOOK_SECRET',
  'PAYPAL_CLIENT_ID',
  'PAYPAL_SECRET',
  'PAYPAL_CLIENT_SECRET',
  'PAYPAL_MODE',
  'PAYPAL_ENVIRONMENT',
  'GOOGLE_ANALYTICS_ID',
  'SENTRY_DSN',
  'AXE_API_KEY',
  'AXE_SERVER_URL',
  'SESSION_LIFETIME',
  'CSRF_TOKEN_LIFETIME',
  'MAX_UPLOAD_SIZE',
  'ALLOWED_FILE_TYPES',
  'API_RATE_LIMIT',
  'API_RATE_WINDOW',
  'CACHE_DRIVER',
  'CACHE_LIFETIME',
  'LOG_LEVEL',
  'LOG_FILE',
  'PAYZINK_ENABLED',
  'PAYZINK_MODE',
  'PAYZINK_API_BASE_URL',
  'PAYZINK_PAYMENT_BASE_URL',
  'PAYZINK_HPP_BASE_URL',
  'PAYZINK_SANDBOX_PUBLISHABLE_KEY',
  'PAYZINK_SANDBOX_SECRET_KEY',
  'PAYZINK_SANDBOX_WEBHOOK_SECRET',
  'PAYZINK_PUBLISHABLE_KEY',
  'PAYZINK_SECRET_KEY',
  'PAYZINK_WEBHOOK_SECRET',
  'PAYZINK_ORDER_ACTION',
  'PAYZINK_CALLBACK_URL',
  'PAYZINK_NOTIFICATION_URL',
  'PAYZINK_WEBHOOK_MAX_AGE',
  'PAYZINK_CURRENCY',
];

function parseDotEnvFile(filePath) {
  const vars = {};
  if (!fs.existsSync(filePath)) return vars;
  const content = fs.readFileSync(filePath, 'utf8');
  for (const rawLine of content.split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) continue;
    const eq = line.indexOf('=');
    if (eq === -1) continue;
    const key = line.slice(0, eq).trim();
    let val = line.slice(eq + 1).trim();
    if (
      (val.length >= 2 && val.startsWith('"') && val.endsWith('"')) ||
      (val.length >= 2 && val.startsWith("'") && val.endsWith("'"))
    ) {
      val = val.slice(1, -1);
    }
    if (key) vars[key] = val;
  }
  return vars;
}

const rootDir = process.cwd();
const distDir = path.join(rootDir, 'dist');
const rootEnv = parseDotEnvFile(path.join(rootDir, '.env'));

const lines = [];
for (const key of ALLOWED_KEYS) {
  const envVal = process.env[key];
  const raw = envVal !== undefined && envVal !== '' ? envVal : rootEnv[key];
  if (raw === undefined || raw === '') continue;
  const clean = String(raw).replace(/[\r\n]/g, '');
  lines.push(`${key}=${clean}`);
}

if (lines.length === 0) {
  console.log('[write-runtime-env] No backend env vars found in build environment; skipping dist/.env.');
  process.exit(0);
}

fs.mkdirSync(distDir, { recursive: true });
const outPath = path.join(distDir, '.env');
fs.writeFileSync(outPath, `${lines.join('\n')}\n`, { encoding: 'utf8', mode: 0o600 });
console.log(`[write-runtime-env] Wrote ${lines.length} runtime env var(s) to dist/.env.`);
