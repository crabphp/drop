import { chromium } from 'playwright';
import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { mkdtemp, open, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { launchOptions, startR2 } from './r2.mjs';

const baseURL = process.env.DROP_BROWSER_URL || 'http://127.0.0.1:8096';
const SIZE = 200_000_000;
const PARTS = 12;
const directory = await mkdtemp(join(tmpdir(), 'drop-file-'));
const path = join(directory, 'video.bin');
const handle = await open(path, 'w');
for (let left = SIZE; left > 0;) { const bytes = randomBytes(Math.min(left, 10_000_000)); await handle.write(bytes); left -= bytes.length; }
await handle.close();
const hash = async (stream) => { const sum = createHash('sha256'); for await (const chunk of stream) sum.update(chunk); return sum.digest('hex'); };
const original = await hash(createReadStream(path));

const r2 = await startR2(baseURL);
const browser = await chromium.launch(launchOptions);
const errors = [];
const until = async (what, check) => {
  for (const end = Date.now() + 30000; !(await check());) {
    assert.ok(Date.now() < end, `Waited too long: ${what}`);
    await new Promise((resolve) => setTimeout(resolve, 50));
  }
};
try {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
  const page = await context.newPage();
  page.setDefaultTimeout(60000);
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('dialog', (dialog) => dialog.accept());
  const saved = () => page.evaluate(() => Object.keys(localStorage).length);
  const item = page.locator('.upload-item').last();
  const choose = () => page.locator('#files').setInputFiles(path);

  // 1. Parts that fail in several ways are sent again, and the file arrives whole.
  const failing = new Map([[3, [503, 'drop']], [5, [403]], [12, ['drop']]]);
  r2.onPart = (number) => failing.get(number)?.shift();
  r2.bytesPerSecond = 12_000_000;
  const asked = [];
  page.on('request', (request) => { if (request.url().endsWith('/parts')) asked.push(request.postDataJSON().parts); });
  await page.goto('/');
  await choose();
  await item.getByText(/^\d+% · [\d.]+ MB of 200 MB · [\d.]+ [KM]B\/s · \d+[sm] left$/).waitFor();
  await page.screenshot({ path: new URL('./artifacts/multipart-progress.png', import.meta.url).pathname });
  await item.locator('input[readonly]').waitFor();
  const link = await item.locator('input[readonly]').inputValue();
  const [[key, object]] = r2.objects;
  assert.equal(object.size, SIZE);
  assert.equal(await hash(r2.read(key)), original);
  assert.equal(object.puts.length, PARTS);
  assert.ok(r2.mostSending > 1 && r2.mostSending <= 4, `${r2.mostSending} parts at once`);
  assert.ok(asked.every((parts) => parts.length <= 8));
  assert.ok(asked.flat().filter((part) => part === 5).length > 1, 'A refused part gets a new URL.');
  assert.deepEqual([...failing.values()].flat(), []);
  assert.equal(await saved(), 0);
  const session = await context.newCDPSession(page);
  await session.send('Performance.enable');
  const heap = (await session.send('Performance.getMetrics')).metrics.find(({ name }) => name === 'JSHeapUsedSize').value;
  assert.ok(heap < 30_000_000, `The page holds ${heap} bytes`);
  console.log(`ok: 200 MB in ${PARTS} parts with failing ones, ${r2.mostSending} at once, page heap ${Math.round(heap / 1e6)} MB`);

  // 2. The download resumes with Range at the same signed URL.
  const redirect = await context.request.get(`${new URL(link).pathname}/download`, { maxRedirects: 0 });
  const signed = new URL(redirect.headers().location);
  assert.ok(Number(signed.searchParams.get('X-Amz-Expires')) > 86000);
  const local = `http://127.0.0.1:8097${signed.pathname}${signed.search}`;
  const rest = await fetch(local, { headers: { Range: `bytes=${SIZE - 1000}-` } });
  assert.equal(rest.status, 206);
  assert.equal((await rest.arrayBuffer()).byteLength, 1000);
  assert.equal(await hash((await fetch(local)).body), original);
  console.log('ok: download whole and with Range');

  // 3. Cancel stops the requests, aborts at R2 and frees the space.
  r2.bytesPerSecond = 3_000_000;
  await choose();
  await until('parts under way', () => r2.sending === 4);
  assert.equal(r2.uploads.size, 1);
  assert.equal(await saved(), 1);
  await item.getByRole('button', { name: 'Cancel' }).click();
  await item.getByText('Cancelled').waitFor();
  await until('abort at R2', () => r2.uploads.size === 0 && r2.sending === 0);
  assert.equal(await saved(), 0);
  assert.equal(r2.objects.size, 1);
  console.log('ok: cancel');

  // 4. After a reload the same file goes on where it stopped.
  r2.bytesPerSecond = 12_000_000;
  await choose();
  await until('some finished parts', () => [...r2.uploads.values()][0]?.puts.length >= 5);
  await until('saved parts', () => page.evaluate(() => JSON.parse(Object.values(localStorage)[0]).etags.filter(Boolean).length >= 4));
  await page.reload();
  await page.getByText(/^Interrupted at \d+% of 200 MB\. Choose the same file to continue\.$/).waitFor();
  await page.screenshot({ path: new URL('./artifacts/multipart-interrupted.png', import.meta.url).pathname });
  await until('the old requests end', () => r2.sending === 0);
  const [upload] = r2.uploads.values();
  const before = upload.puts.length;
  await choose();
  await item.getByText('Resuming').waitFor();
  assert.equal(await page.locator('.upload-item').count(), 1);
  await item.locator('input[readonly]').waitFor();
  const resumed = [...r2.objects.values()].at(-1);
  assert.equal(await hash(r2.read([...r2.objects.keys()].at(-1))), original);
  // Only parts whose answer the closed page never saw are sent twice.
  assert.ok(before >= 5 && resumed.puts.length < PARTS + 4, `${resumed.puts.length} parts sent`);
  assert.equal(await saved(), 0);
  console.log('ok: resume after a reload');

  // 5. A lost connection is waited for.
  await choose();
  await until('some finished parts', () => [...r2.uploads.values()][0]?.puts.length >= 2);
  await context.setOffline(true);
  await item.getByText(/waiting for the connection/).waitFor();
  await context.setOffline(false);
  await item.locator('input[readonly]').waitFor();
  assert.equal(await hash(r2.read([...r2.objects.keys()].at(-1))), original);
  console.log('ok: lost connection');

  // 6. An interrupted upload can be dropped.
  await choose();
  await until('parts under way', () => r2.sending === 4);
  await page.reload();
  await page.getByText(/^Interrupted at/).waitFor();
  await item.getByRole('button', { name: 'Cancel' }).click();
  await until('abort at R2', () => r2.uploads.size === 0);
  assert.equal(await page.locator('.upload-item').count(), 0);
  assert.equal(await saved(), 0);
  console.log('ok: cancel after a reload');

  // 7. A bucket that hides the ETag is explained, and leaves nothing behind.
  r2.exposeEtag = false;
  r2.bytesPerSecond = Infinity;
  await choose();
  await item.getByText(/does not show the ETag.*"ExposeHeaders": \["ETag"\]/).waitFor();
  await until('abort at R2', () => r2.uploads.size === 0);
  assert.equal(await saved(), 0);
  console.log('ok: missing ETag header');

  // A page never sent a request R2 did not expect.
  assert.deepEqual(r2.refused.filter((why) => /Signature|Unsigned|Expired|Invalid|TooSmall/.test(why)), []);
  assert.deepEqual(errors, []);
  console.log('Multipart browser checks passed.');
} finally {
  await browser.close();
  await r2.close();
  await rm(directory, { recursive: true, force: true });
}
