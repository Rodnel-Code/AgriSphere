// Run against the local container with no database credentials.
import assert from 'node:assert/strict';
import { setTimeout as sleep } from 'node:timers/promises';

const origin = 'http://127.0.0.1:' + (process.env.TEST_PORT || '8080');
for (let attempt = 0; attempt < 30; attempt++) {
  try {
    const response = await fetch(origin, { signal: AbortSignal.timeout(2000) });
    if (response.ok) break;
  } catch {
    // The web server may still be starting.
  }
  await sleep(500);
}
for (const [path, marker] of [
  ['/', 'assets/app.js'],
  ['/index.php?view=01', 'id="loginForm"'],
  ['/index.php?view=02', 'id="fullName"'],
  ['/assets/app.js', 'async function render'],
  ['/assets/app.css', '@font-face'],
  ['/assets/theme.css', '.font-body'],
]) {
  const response = await fetch(origin + path, { redirect: 'manual' });
  assert.equal(response.status, 200, path);
  assert.ok((await response.text()).includes(marker), path);
}
const image = await fetch(origin + '/assets/images/image.png');
assert.equal(image.headers.get('content-type'), 'image/png');
const cron = await fetch(origin + '/cron.php');
assert.equal(cron.status, 403, 'Cron must stay disabled without CRON_SECRET');
console.log('Public pages, assets and unconfigured cron passed.');
