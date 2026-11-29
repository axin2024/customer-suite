'use strict';

const assert = require('node:assert/strict');
const { join } = require('node:path');
const { chromium } = require(process.env.CRM_TEST_PLAYWRIGHT || 'playwright');

const env = process.env;
const opening = JSON.parse(env.CRM_BROWSER_OPENING);
const register = `/?company=${env.CRM_BROWSER_BILLING_ID}&view=subscriptions`;

async function check(browser, width, output) {
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  page.setDefaultTimeout(8500);
  try {
    await page.goto(env.CRM_TEST_URL);
    await page.getByLabel('工作邮箱').fill(env.CRM_BROWSER_EMAIL);
    await page.getByLabel('密码').fill(env.CRM_BROWSER_PASSWORD);
    await page.getByRole('button', { name: '登录', exact: true }).press('Enter');
    await page.getByRole('button', { name: '退出', exact: true }).waitFor();
    assert.equal((await page.goto(env.CRM_TEST_URL + register)).status(), 200);
    const simulation = page.getByRole('region', { name: '套餐权益模拟', exact: true });
    const simulate = async subscription => {
      for (const [name, value] of Object.entries({plan: opening.plan_id, signed_on: '2027-04-01',
        service_company: opening.service_company_id, service_account: opening.service_account_id,
        subscription: subscription ?? '', balance_on: subscription ? '2027-04-01' : ''})) {
        await simulation.locator(`[name=${name}]`).fill(String(value));
      }
      const [response] = await Promise.all([
        page.waitForResponse(item => new URL(item.url()).searchParams.get('simulate') === '1'),
        simulation.getByRole('button', {name: '比较权益版本', exact: true}).press('Enter'),
      ]);
      if (!response.ok()) throw new Error(`Entitlement comparison returned ${response.status()}: ${await simulation.getByRole('alert').textContent()}`);
      await simulation.getByRole('heading', {name: '协作订阅新版 · TEAMS · 权益版本 2', exact: true}).waitFor();
      const forecast = simulation.getByLabel('套餐限额对照').getByRole('row').filter({hasText: 'api_calls'});
      assert.deepEqual(await forecast.getByRole('cell').allTextContents(), ['100','250','+150']);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    };
    await simulate(null);
    if (width === 1440) await simulation.screenshot({path: join(output,'entitlement-simulation-1440.png')});
    await page.goto(env.CRM_TEST_URL + register);
    await page.getByText('按已签合同开通', { exact: true }).press('Enter');
    for (const [key, value] of Object.entries(opening)) {
      const field = page.locator(`[name="data[${key}]"]`);
      if (key === 'mode') await field.selectOption(value);
      else await field.fill(String(value));
    }
    await page.getByRole('button', { name: '核对开通条件', exact: true }).press('Enter');
    const confirm = page.getByRole('region', { name: '确认订阅开通', exact: true });
    await confirm.getByText(/计量运营 · 集团付款主体 web/).waitFor();
    await confirm.getByText(`EAST · EAST 服务客户 #${opening.service_account_id}`, { exact: true }).waitFor();
    await confirm.getByText(`合同 #${opening.agreement_id} · 签署版本 1 · 第 1 行 · TEAMS`, { exact: true }).waitFor();
    await confirm.getByText('2027-03-01 至 2027-05-01（截止日不含） · Asia/Shanghai', { exact: true }).waitFor();
    await confirm.getByText(/权益版本 1 · 2027-02-01\s+至 2027-04-01/).waitFor();
    await confirm.getByRole('heading', { name: '2027-03 首期权益' }).waitFor();
    await confirm.getByText('api_calls · 100 单位 · 超量单价 CNY 2.00', { exact: true }).waitFor();
    assert.equal(new URL(page.url()).hash, '#subscription-opening');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await confirm.screenshot({ path: join(output, `opening-preview-${width}.png`) });

    if (width === 390) {
      await confirm.getByRole('button', { name: '确认开通订阅', exact: true }).press('Enter');
      await page.getByText(/2027-03-01 至 2027-05-01.*权益版本 1/).waitFor();
      const actual = new URL(page.url());
      assert.match(actual.searchParams.get('id'), /^\d+$/);
      actual.searchParams.set('date', '2027-03-01');
      assert.equal((await page.goto(actual.href)).status(), 200);
      const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: 'api_calls', exact: true }) });
      assert.deepEqual(await row.getByRole('cell').allTextContents(), ['api_calls', '100', '0', '100', '2.00']);
      await row.screenshot({ path: join(output, 'opening-entitlement-390.png') });
      const subscription = actual.searchParams.get('id');
      await page.goto(env.CRM_TEST_URL + register);
      await simulate(subscription);
      await simulation.getByRole('heading', {name: `实际余额 · 订阅 #${subscription} · 权益版本 1`, exact: true}).waitFor();
      const observed = simulation.getByLabel('实际订阅余额').getByRole('row').filter({hasText: 'api_calls'});
      assert.deepEqual(await observed.getByRole('cell').allTextContents(), ['100','0','100']);
      await simulation.screenshot({path: join(output,'entitlement-simulation-390.png')});
    }
  } finally {
    await page.context().close();
  }
}

(async () => {
  assert.match(env.CRM_TEST_URL, /^http:\/\/127\.0\.0\.1:\d+$/);
  const browser = await chromium.launch({ executablePath: env.CRM_TEST_CHROME || undefined });
  try {
    for (const width of [1440, 390]) await check(browser, width, process.argv[2]);
    console.log('Desktop and phone verified the signed-rate preview and entitlement comparison. Phone confirmed opening and checked the actual frozen balance.');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
