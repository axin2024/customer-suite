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
    assert.equal((await page.goto(env.CRM_TEST_URL + env.CRM_BROWSER_CONTRACT_PATH)).status(), 200);
    const comparison = page.getByRole('region', { name: '报价与合同条款' });
    const quote = comparison.getByRole('region', { name: '签约所用报价第 1 版' });
    const contract = comparison.getByRole('region', { name: '合同第 2 版' });
    await quote.getByText('维护服务条款', { exact: true }).waitFor();
    await contract.getByText('第 2 版待复核条款', { exact: true }).waitFor();
    await contract.getByText('HTTP-REVIEW-2', { exact: true }).waitFor();
    const left = await quote.boundingBox();
    const right = await contract.boundingBox();
    if (width === 1440) assert.ok(left.x < right.x && Math.abs(left.y - right.y) <= 1);
    else assert.ok(Math.abs(left.x - right.x) <= 1 && right.y >= left.y + left.height);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await comparison.screenshot({ path: join(output, `signed-quote-contract-${width}.png`) });

    const original = page.locator('section').filter({ has: page.getByRole('heading', { name: '版本记录', exact: true }) })
      .getByRole('link', { name: /^第 1 版/ });
    await original.press('Enter');
    await comparison.getByRole('region', { name: '合同第 1 版' }).getByText(env.CRM_BROWSER_SIGNING_REF, { exact: true }).waitFor();
    await quote.getByRole('link', { name: '查看原报价版本' }).press('Enter');
    await page.getByRole('heading', { name: '报价条款和审批' }).waitFor();
    const parameters = new URL(page.url()).searchParams;
    assert.equal(parameters.get('id'), env.CRM_BROWSER_QUOTE_ID);
    assert.equal(parameters.get('revision'), '1');
    return { width, original_quote: 1, signed_contract: 2, historical_contract: 1 };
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
    console.log(JSON.stringify({ chromium: browser.version(), contract_comparison: proof }));
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
