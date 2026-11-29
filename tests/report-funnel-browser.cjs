'use strict';

const assert = require('node:assert/strict');
const { join } = require('node:path');
const { chromium } = require(process.env.CRM_TEST_PLAYWRIGHT || 'playwright');

async function enter(page, control) {
  await control.waitFor();
  for (let step = 0; step < 140; step++) {
    if (await control.evaluate(element => element === document.activeElement)) {
      await page.keyboard.press('Enter');
      return;
    }
    await page.keyboard.press('Tab');
  }
  assert.fail('Report control could not be reached by Tab');
}

async function probe(browser, width, output, env) {
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  page.setDefaultTimeout(8500);
  const base = env.CRM_TEST_URL;
  try {
    await page.goto(base);
    await page.getByLabel('工作邮箱').fill(env.CRM_BROWSER_EMAIL);
    await page.getByLabel('密码').fill(env.CRM_BROWSER_PASSWORD);
    await enter(page, page.getByRole('button', { name: '登录', exact: true }));
    await page.getByRole('button', { name: '退出', exact: true }).waitFor();
    assert.equal((await page.goto(base + env.CRM_BROWSER_REPORT_PATH)).status(), 200);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.getByText('当前公司范围').getByText('第一分公司工作台', { exact: true }).waitFor();
    assert.equal(await page.getByText('报表子公司独立数据', { exact: true }).count(), 0);
    const funnel = page.getByRole('region', { name: '商机转化漏斗' });
    const chart = funnel.locator('.report-funnel');
    const quoteBar = chart.getByRole('link', { name: /^曾报价\s+1 项$/ });
    assert.equal(await quoteBar.locator('meter').getAttribute('value'), '1');
    await funnel.screenshot({ path: join(output, `funnel-${width}.png`) });
    await enter(page, funnel.getByText('查看阶段金额表', { exact: true }));
    const table = funnel.getByRole('table', { name: '商机阶段金额（人民币）' });
    const quoteRow = table.getByRole('row').filter({ has: page.getByRole('link', { name: '曾报价', exact: true }) });
    await quoteRow.getByRole('cell', { name: '1', exact: true }).waitFor();
    const amount = await quoteRow.getByRole('cell', { name: /^¥\d+\.\d{2}$/ }).textContent();
    assert.equal((await quoteBar.getAttribute('href')), await quoteRow.getByRole('link').getAttribute('href'));
    await table.screenshot({ path: join(output, `funnel-amounts-${width}.png`) });
    await enter(page, quoteRow.getByRole('link', { name: '曾报价', exact: true }));
    const rows = page.locator('#report-rows');
    await rows.getByText('漏斗阶段 曾报价', { exact: true }).waitFor();
    const url = new URL(page.url());
    assert.equal(url.searchParams.get('scope_company'), env.CRM_BROWSER_COMPANY);
    assert.equal(url.searchParams.get('funnel_stage'), 'proposal');
    await page.waitForFunction(() => document.activeElement.id === 'report-rows');
    await rows.getByRole('link', { name: '设备维护报价', exact: true }).waitFor();
    assert.equal(await rows.getByRole('row').count(), 2);
    assert.equal((await rows.getByRole('cell', { name: /^¥\d+\.\d{2}$/ }).textContent()).trim(), amount.trim());
    await rows.screenshot({ path: join(output, `funnel-drill-${width}.png`) });

    assert.equal((await page.goto(base + env.CRM_BROWSER_FORECAST_PATH)).status(), 200);
    const period = page.getByRole('heading', { name: '预期成交周期与币种汇总' }).locator('..');
    assert.deepEqual(await period.locator('time').allTextContents(), [env.CRM_BROWSER_PERIOD_START, env.CRM_BROWSER_PERIOD_END]);
    await period.getByRole('cell', { name: 'CNY', exact: true }).waitFor();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await period.screenshot({ path: join(output, `forecast-period-${width}.png`) });
    console.log(`${width}px funnel and drill agree on one opportunity and ${amount.trim()}, forecast dates read back`);
  } finally {
    await page.context().close();
  }
}

(async () => {
  const env = process.env;
  assert.match(env.CRM_TEST_URL, /^http:\/\/127\.0\.0\.1:\d+$/);
  const browser = await chromium.launch({ executablePath: env.CRM_TEST_CHROME || undefined });
  try {
    for (const width of [1440, 390]) await probe(browser, width, process.argv[2], env);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
