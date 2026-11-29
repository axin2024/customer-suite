'use strict';

const assert = require('node:assert/strict');
const { join } = require('node:path');
const { chromium } = require(process.env.CRM_TEST_PLAYWRIGHT || 'playwright');

async function check(browser, width, env, output) {
  const page = await browser.newPage({viewport: {width, height: 900}});
  page.setDefaultTimeout(8500);
  try {
    await page.goto(env.CRM_TEST_URL);
    await page.getByLabel('工作邮箱').fill(env.CRM_BROWSER_EMAIL);
    await page.getByLabel('密码').fill(env.CRM_BROWSER_PASSWORD);
    await page.getByRole('button', {name: '登录', exact: true}).press('Enter');
    await page.getByRole('button', {name: '退出', exact: true}).waitFor();
    assert.equal((await page.goto(env.CRM_TEST_URL + env.CRM_BROWSER_MERGE_PATH)).status(), 200);
    const preview = page.getByRole('region', {name: '归并重复客户'});
    const sourceId = preview.getByLabel('被归并档案编号');
    const previewButton = preview.getByRole('button', {name: '预览归并', exact: true});
    const confirmButton = preview.getByRole('button', {name: '确认归并', exact: true});
    assert.equal(await confirmButton.count(), 0);
    await sourceId.fill(env.CRM_BROWSER_MERGE_SOURCE);
    await page.keyboard.press('Tab');
    assert.ok(await previewButton.evaluate(node => document.activeElement === node));
    await page.keyboard.press('Enter');
    const retained = preview.getByRole('region', {name: /^保留主档 · 归并验收保留主体 #/});
    const source = preview.getByRole('region', {name: '被归并档案 · 归并验收历史主体 #' + env.CRM_BROWSER_MERGE_SOURCE});
    await retained.getByRole('link', {name: '保留主体设备询价', exact: true}).waitFor();
    await source.getByRole('link', {name: '历史主体维护商机', exact: true}).waitFor();
    assert.equal(await source.getByRole('link', {name: '保留主体设备询价', exact: true}).count(), 0);
    assert.equal(await retained.getByRole('link', {name: '历史主体维护商机', exact: true}).count(), 0);
    assert.match(await source.locator('ol').innerText(), /添加档案来源.*测试工作台销售/);
    assert.match(await retained.locator('ol').innerText(), /建立档案.*测试工作台销售/);
    const versions = preview.locator('input[name="data[source_version]"]');
    assert.equal(await versions.getAttribute('value'), '2');
    await confirmButton.waitFor();
    const left = await retained.boundingBox();
    const right = await source.boundingBox();
    if (width === 1440) assert.ok(left.x < right.x && Math.abs(left.y - right.y) <= 1);
    else assert.ok(Math.abs(left.x - right.x) <= 1 && right.y >= left.y + left.height);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await preview.screenshot({path: join(output, 'account-merge-' + width + '.png')});
    await sourceId.fill(env.CRM_BROWSER_MERGE_MISMATCH);
    await previewButton.press('Enter');
    assert.match(await preview.getByRole('status').innerText(), /识别证据不足/);
    assert.equal(await confirmButton.count(), 0);
    if (width === 390) await preview.screenshot({path: join(output, 'account-merge-mismatch-390.png')});
    return {width, source: Number(env.CRM_BROWSER_MERGE_SOURCE), version: 2, compares_distinct_activity: true,
      same_name_different_registration_blocked: true};
  } finally {
    await page.context().close();
  }
}

(async () => {
  const env = process.env;
  assert.match(env.CRM_TEST_URL, /^http:\/\/127\.0\.0\.1:\d+$/);
  const browser = await chromium.launch({executablePath: env.CRM_TEST_CHROME || undefined});
  try {
    const proof = [];
    for (const width of [1440, 390]) proof.push(await check(browser, width, env, process.argv[2]));
    console.log(JSON.stringify({chromium: browser.version(), account_merge_preview: proof}));
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
