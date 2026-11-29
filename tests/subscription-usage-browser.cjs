'use strict';

const assert = require('node:assert/strict');
const { join } = require('node:path');
const { chromium } = require(process.env.CRM_TEST_PLAYWRIGHT || 'playwright');

async function check(browser, width, env, output) {
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  page.setDefaultTimeout(8500);
  try {
    await page.goto(env.CRM_TEST_URL);
    await page.getByLabel('工作邮箱').fill(env.CRM_BROWSER_EMAIL);
    await page.getByLabel('密码').fill(env.CRM_BROWSER_PASSWORD);
    await page.getByRole('button', { name: '登录', exact: true }).press('Enter');
    await page.getByRole('button', { name: '退出', exact: true }).waitFor();
    assert.equal((await page.goto(env.CRM_TEST_URL + env.CRM_BROWSER_SUBSCRIPTION_PATH)).status(), 200);
    await page.getByLabel('发生日（UTC）').fill('2027-02-28');
    await page.getByLabel('来源', { exact: true }).fill('S1');
    await page.getByLabel('事件号', { exact: true }).fill('E82');
    await page.getByLabel('受理结果').selectOption('conflict');
    await page.getByRole('button', { name: '筛选事件' }).press('Enter');
    const group = page.getByRole('region', { name: 'S1 / E82', exact: true });
    await group.getByText('已入账 1 · 重复投递 2 · 差异 1', { exact: true }).waitFor();
    assert.equal(await group.count(), 1);
    const charge = `用量 #${env.CRM_BROWSER_USAGE_ID} · 计费期间 2027-03`;
    await group.getByText(charge, { exact: true }).waitFor();
    await page.locator('#usage-events').screenshot({ path: join(output, `usage-event-group-${width}.png`) });
    await group.getByRole('link', { name: '展开处理回执' }).press('Enter');
    const receipts = page.getByRole('region', { name: 'S1 / E82 的处理回执' });
    const first = receipts.getByRole('region', { name: /^已入账 #/ });
    const attempts = receipts.getByRole('region', { name: /^重复投递 #/ });
    const conflict = receipts.getByRole('region', { name: /^待核查差异 #/ });
    await first.getByText('api_calls · 提交 10 单位', { exact: true }).waitFor();
    assert.equal(await attempts.count(), 2);
    await conflict.getByText('api_calls · 提交 12 单位', { exact: true }).waitFor();
    assert.equal(await receipts.getByText(charge, { exact: true }).count(), 4);
    assert.equal(new URL(page.url()).hash, '#usage-event-result');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await receipts.screenshot({ path: join(output, `usage-event-receipts-${width}.png`) });
    await receipts.getByRole('link', { name: '返回计量接收记录' }).press('Enter');
    await group.getByRole('link', { name: '展开处理回执' }).waitFor();
    assert.equal(new URL(page.url()).searchParams.get('usage_source'), 'S1');
    assert.equal(await receipts.count(), 0);
    return { width, event: 'S1/E82', accepted: 1, duplicate: 2, conflict: 1, billing_period: '2027-03' };
  } finally {
    await page.context().close();
  }
}

(async () => {
  const env = process.env;
  assert.match(env.CRM_TEST_URL, /^http:\/\/127\.0\.0\.1:\d+$/);
  const browser = await chromium.launch({ executablePath: env.CRM_TEST_CHROME || undefined });
  try {
    const proof = [];
    for (const width of [1440, 390]) proof.push(await check(browser, width, env, process.argv[2]));
    console.log(JSON.stringify(proof));
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
