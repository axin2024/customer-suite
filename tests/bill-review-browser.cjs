'use strict';

const assert = require('node:assert/strict');
const { join } = require('node:path');
const { chromium } = require(process.env.CRM_TEST_PLAYWRIGHT || 'playwright');

const fixture = JSON.parse(process.env.CRM_BROWSER_BILL);
const [stage, evidence] = process.argv.slice(2);

async function focus(page, id) {
  await page.waitForFunction(expected => document.activeElement.id === expected, id);
}

async function verify(browser, width) {
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  page.setDefaultTimeout(10000);
  try {
    await page.goto(fixture.url);
    await page.getByLabel('工作邮箱').fill(fixture.finance.email);
    await page.getByLabel('密码').fill(fixture.password);
    await page.getByRole('button', { name: '登录', exact: true }).press('Enter');
    await page.getByRole('button', { name: '退出', exact: true }).waitFor();
    const id = stage === 'adjustment' ? fixture.adjustment : fixture.statement.id;
    const bill = page.getByRole('region', { name: new RegExp('账单 #' + id + '$') });
    const draw = async name => {
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
      await page.screenshot({ path: join(evidence, `${name}-${width}.png`) });
    };
    const jump = async (amount, kind, row) => {
      await bill.getByRole('link', { name: amount, exact: true }).press('Enter');
      await focus(page, `billing-lines-${kind}`);
      await bill.getByLabel(new RegExp(row[0] + '明细$')).getByRole('row', { name: row[1] }).waitFor();
    };
    if (stage === 'review') {
      await page.goto(fixture.url + fixture.page);
      const draft = page.locator('details').filter({ has: page.getByText('生成或重算月度草账', { exact: true }) });
      await draft.locator('summary').press('Enter');
      await draft.getByLabel('账期', { exact: true }).fill('2027-03');
      await draft.getByRole('button', { name: '计算账单', exact: true }).press('Enter');
      await focus(page, 'subscription-bill');
      await bill.getByText(`版本 v${fixture.statement.version} · 待复核`, { exact: true }).waitFor();
      await jump('固定费 100.00 CNY', 'fixed', ['固定费', /固定费.*100\.00 CNY/]);
      await jump('超量费 40.00 CNY', 'overage', ['超量费', new RegExp(`超量费.*${fixture.overage.usage_id}.*20.*40\\.00 CNY`)]);
      await draw('draft');
      if (width === 1440) {
        const lock = page.locator('details').filter({ has: page.getByText('复核草账', { exact: true }) });
        await lock.locator('summary').press('Enter');
        await lock.getByRole('button', { name: '锁定当前版本', exact: true }).press('Enter');
        await focus(page, 'subscription-bill');
        await bill.getByText(`版本 v${fixture.statement.version} · 已锁定`, { exact: true }).waitFor();
        await draw('locked');
      }
    } else {
      await page.goto(fixture.url + fixture.page + `&statement=${id}#subscription-bill`);
      await bill.getByText('版本 v1 · 已锁定', { exact: true }).waitFor();
      if (stage === 'held') {
        await bill.getByText(/争议冻结 10\.00 CNY/).waitFor();
        const link = bill.getByRole('link', { name: `争议 #${fixture.dispute}`, exact: true });
        await link.press('Enter');
        await focus(page, `billing-dispute-${fixture.dispute}`);
        const detail = bill.getByRole('region', { name: `争议 #${fixture.dispute}`, exact: true });
        for (const fact of [`继续冻结 · 用量 #${fixture.overage.usage_id} · 5 单位`, '冻结金额 10.00 CNY',
          '申诉原因 核实五次重复调用', '复核依据 等待服务端复核', `处理人 测试财务吴澄 #${fixture.finance.id}`]) {
          await detail.getByText(fact, { exact: true }).waitFor();
        }
        await draw('held');
        await detail.getByRole('link', { name: '返回账单行', exact: true }).press('Enter');
        await focus(page, `billing-dispute-link-${fixture.dispute}`);
      } else {
        await jump('跨期调整 -10.00 CNY', 'adjustment', ['跨期调整',
          new RegExp(`2027-03.*跨期调整.*${fixture.overage.usage_id}.*-10\\.00 CNY`)]);
        await draw('adjustment');
      }
    }
    return { width, stage, statement: id, revision: fixture.statement.version };
  } finally {
    await page.close();
  }
}

async function main() {
  const browser = await chromium.launch({ executablePath: process.env.CRM_TEST_CHROME });
  try {
    console.log(JSON.stringify([await verify(browser, 390), await verify(browser, 1440)]));
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
