const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.CRM_TEST_PLAYWRIGHT || 'playwright');

const fixture = JSON.parse(process.env.CRM_TEST_RETENTION_FIXTURE);
const evidence = process.env.CRM_TEST_RETENTION_EVIDENCE;

async function focusWithTab(page, target) {
  await target.waitFor();
  for (let index = 0; index < 80; index++) {
    if (await target.evaluate(element => element === document.activeElement)) return;
    await page.keyboard.press('Tab');
  }
  assert.fail('Tab navigation did not reach the expected control');
}

async function activate(page, target) {
  await focusWithTab(page, target);
  await page.keyboard.press('Enter');
}

async function login(page, email) {
  await page.goto(fixture.url);
  await focusWithTab(page, page.getByLabel('工作邮箱'));
  await page.keyboard.insertText(email);
  await focusWithTab(page, page.getByLabel('密码'));
  await page.keyboard.insertText(fixture.password);
  await activate(page, page.getByRole('button', { name: '登录', exact: true }));
  await page.getByRole('button', { name: '退出', exact: true }).waitFor();
}

async function assertWidth(page) {
  const widths = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    page: document.documentElement.scrollWidth,
  }));
  assert.equal(widths.page, widths.viewport, `Page overflow at ${widths.viewport}px`);
}

async function screenshot(page, name) {
  if (evidence) await page.screenshot({ path: path.join(evidence, `${name}.png`) });
}

async function renewalJourney(browser, width) {
  const context = await browser.newContext({ viewport: { width, height: 900 } });
  try {
    const page = await context.newPage();
    await login(page, fixture.logins.owner);
    await page.goto(fixture.url + fixture.board);
    await assertWidth(page);
    const row = page.locator(`#retention-${fixture.renewal}`);
    const caseLink = row.getByRole('link', { name: /集团付款主体/ });
    await activate(page, caseLink);
    await page.getByRole('heading', { name: '风险依据', exact: true }).waitFor();
    await assertWidth(page);
    await screenshot(page, `renewal-${width}`);

    await activate(page, page.getByRole('link', { name: /查看评分依据/ }));
    const snapshot = page.locator('#health-snapshot');
    await snapshot.filter({ hasText: `快照 #${fixture.health} · 评分模型 v2` }).waitFor();
    await page.waitForFunction(() => document.activeElement.id === 'health-snapshot');
    assert.equal(new URL(page.url()).searchParams.get('snapshot'), String(fixture.health));
    const history = page.getByRole('region', { name: '健康度历史' });
    const latest = history.locator(`#health-record-${fixture.health}`);
    const prior = history.locator(`#health-record-${fixture.priorHealth}`);
    assert.match(await latest.innerText(), /评分模型 v2/);
    assert.match(await prior.innerText(), /评分模型 v1/);
    assert.equal(await latest.getAttribute('aria-current'), 'true');
    await assertWidth(page);
    await screenshot(page, `health-risk-${width}`);
    await activate(page, prior);
    await snapshot.filter({ hasText: `快照 #${fixture.priorHealth} · 评分模型 v1` }).waitFor();
    await history.getByText(/未解决工单 .*已升级 .*扣/).waitFor();
    await activate(page, history.getByRole('link', { name: '返回健康度历史' }));
    await page.waitForFunction(id => document.activeElement.id === id, `health-record-${fixture.priorHealth}`);
    assert.equal(await prior.getAttribute('aria-current'), 'true');
    await assertWidth(page);
    await screenshot(page, `health-history-${width}`);
    await page.goto(fixture.url + fixture.casePath);
    await activate(page, page.getByRole('link', { name: '查看触达回执', exact: true }));
    await page.locator(`#outreach-${fixture.outreach}`).waitFor();
    await page.goBack();
    await page.getByText('与采购负责人核对续期范围', { exact: true }).waitFor();

    await activate(page, page.getByRole('link', { name: `查看订阅 ${fixture.subscription} 的月度账单`, exact: true }));
    const statements = page.locator('#subscription-statements');
    await statements.getByRole('row', { name: /2027-04.*已锁定/ }).waitFor();
    await assertWidth(page);
    await activate(page, statements.getByRole('link', { name: '2027-04', exact: true }));
    const bill = page.locator('#subscription-bill');
    await bill.getByRole('heading', { name: `2027-04 账单 #${fixture.statement}` }).waitFor();
    await bill.getByRole('cell', { name: '跨期调整', exact: true }).first().waitFor();
    await assertWidth(page);
    await screenshot(page, `locked-bill-${width}`);

    await activate(page, bill.getByRole('link', { name: `← 返回续约 #${fixture.renewal}` }));
    await activate(page, page.getByRole('link', { name: '← 返回 2027-04 续约看板' }));
    await row.waitFor();
    const returned = new URL(page.url());
    assert.equal(returned.searchParams.get('month'), '2027-04');
    assert.equal(returned.searchParams.get('before'), String(fixture.cursor));
    assert.equal(returned.hash, `#retention-${fixture.renewal}`);
    await assertWidth(page);
    return { width, input: 'keyboard', restoredMonth: '2027-04', restoredRow: fixture.renewal, statement: fixture.statement,
      health: { originalLink: fixture.health, currentModel: 2, history: fixture.priorHealth, historicalModel: 1, focusReturned: true } };
  } finally {
    await context.close();
  }
}

async function previewJourney(browser, width) {
  const context = await browser.newContext({ viewport: { width, height: 900 } });
  try {
    const page = await context.newPage();
    await login(page, fixture.changeManager);
    const preview = page.locator('#change-preview');
    const form = page.locator('details').filter({ has: page.getByText('试算合同变更', { exact: true }) });
    const submit = async (kind, date) => {
      await activate(page, form.locator('summary'));
      await form.getByLabel('变更类型').selectOption(kind);
      await form.getByLabel('变更日期（取消时选申请日）').fill(date);
      await form.getByLabel('变更依据').fill('核对两个账期的固定费');
      if (kind === 'change') {
        await form.getByLabel('目标套餐编号').fill(String(fixture.changePlan));
        await form.getByLabel('目标价格版本').fill('1');
      }
      await activate(page, form.getByRole('button', { name: '试算当期费用' }));
      await page.getByRole('status').filter({ hasText: '试算已完成，订阅及账单维持原版本。' }).waitFor();
      await preview.waitFor();
      await assertWidth(page);
      await preview.scrollIntoViewIfNeeded();
    };
    await page.goto(fixture.url + fixture.changePath);
    await submit('change', '2027-04-16');
    await preview.getByText(/生效 2027-04-16/).waitFor();
    await preview.getByRole('row', { name: /2027-04.*100\.00 CNY.*130\.00 CNY.*30\.00 CNY.*2027-05/ }).waitFor();
    await preview.getByRole('row', { name: /api_calls.*100.*150/ }).waitFor();
    await page.locator('#subscription-statements').getByRole('row', { name: /2027-04.*已锁定/ }).waitFor();
    await screenshot(page, `change-locked-${width}`);

    await page.goto(fixture.url + fixture.cancellationPath);
    await submit('cancel', '2027-05-20');
    await preview.getByText(/生效 2027-06-01/).waitFor();
    await preview.getByRole('row', { name: /2027-05.*100\.00 CNY.*100\.00 CNY.*无调整/ }).waitFor();
    await preview.getByRole('row', { name: /2027-06.*100\.00 CNY.*0\.00 CNY.*-100\.00 CNY.*2027-06/ }).waitFor();
    await preview.getByRole('row', { name: /api_calls.*100.*0/ }).waitFor();
    await screenshot(page, `cancel-next-${width}`);
    return { width, lockedPeriod: '2027-04', adjustmentPeriod: '2027-05', cancellationEffective: '2027-06-01' };
  } finally {
    await context.close();
  }
}

async function currencyJourney(browser, width) {
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  try {
    await login(page, fixture.logins.owner);
    await page.goto(fixture.url + fixture.currencyBoard);
    const totals = page.locator('.retention-summary tbody').getByRole('row');
    assert.equal(await totals.count(), 2);
    await totals.filter({ hasText: /CNY\s*1150\.00 CNY/ }).waitFor();
    await totals.filter({ hasText: /USD\s*720\.00 USD/ }).waitFor();
    await assertWidth(page);
    await screenshot(page, `currency-subtotals-${width}`);
    const asOf = await page.locator('.renewal-window-date time').getAttribute('datetime');
    const daysLeft = (Date.parse('2027-05-01') - Date.parse(asOf)) / 86400000;
    const windowLabel = daysLeft <= 0 ? '已到期' : daysLeft <= 30 ? '未来 30 天内到期' : '30 天后到期';
    const dueGroup = page.getByRole('region', { name: windowLabel, exact: true });
    assert.equal(await dueGroup.locator('.renewal-case').count(), 2);
    if (evidence) await dueGroup.screenshot({ path: path.join(evidence, `due-window-${width}.png`) });

    for (const item of [
      { id: fixture.renewal, subscription: fixture.subscription, statement: fixture.statement, currency: 'CNY', forecast: '1150.00' },
      { id: fixture.usdRenewal, subscription: fixture.usdSubscription, statement: fixture.usdStatement, currency: 'USD', forecast: '720.00' },
    ]) {
      const card = page.locator(`#retention-${item.id}`);
      await activate(page, card.getByRole('link', { name: /集团付款主体/ }));
      await page.locator('.renewal-heading').getByText(`预计续期 ${item.forecast} ${item.currency}`, { exact: false }).waitFor();
      assert.equal(await page.locator('.renewal-subscriptions li').count(), 1);
      await activate(page, page.getByRole('link', { name: `查看订阅 ${item.subscription} 的月度账单`, exact: true }));
      const statements = page.locator('#subscription-statements');
      await statements.getByRole('row', { name: new RegExp(`2027-04.*已锁定.*${item.currency}`) }).waitFor();
      await activate(page, statements.getByRole('link', { name: '2027-04', exact: true }));
      const bill = page.locator('#subscription-bill');
      await bill.getByRole('heading', { name: `2027-04 账单 #${item.statement}` }).waitFor();
      await bill.getByText(new RegExp(`合计 .*${item.currency}`)).waitFor();
      assert.equal(await bill.getByText(item.currency === 'CNY' ? / USD/ : / CNY/).count(), 0);
      await assertWidth(page);
      await activate(page, bill.getByRole('link', { name: `← 返回续约 #${item.id}` }));
      await activate(page, page.getByRole('link', { name: '← 返回 2027-04 续约看板' }));
    }
    return { width, currencies: ['CNY', 'USD'], payer: 'single', forecastMinor: [115000, 72000], dueWindow: windowLabel, asOf };
  } finally {
    await page.close();
  }
}

async function main() {
  if (evidence) fs.mkdirSync(evidence, { recursive: true });
  const browser = await chromium.launch({ executablePath: process.env.CRM_TEST_CHROME || undefined });
  try {
    const journeys = [];
    for (const width of [1440, 768, 390, 320]) journeys.push(await renewalJourney(browser, width));
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await login(page, fixture.logins.peer);
    for (const link of [fixture.casePath, fixture.billPath]) {
      const response = await page.goto(fixture.url + link);
      assert.equal(response.status(), 404);
      assert.equal(await page.getByText('集团付款主体', { exact: true }).count(), 0);
    }
    await screenshot(page, 'unassigned-bill-denied-390');
    const previews = [];
    for (const width of [1440, 390]) previews.push(await previewJourney(browser, width));
    const currencies = [];
    for (const width of [1440, 390]) currencies.push(await currencyJourney(browser, width));
    const result = { journeys, previews, currencies, unassignedCase: 404, unassignedBill: 404 };
    if (evidence) fs.writeFileSync(path.join(evidence, 'retention.json'), JSON.stringify(result, null, 2));
    console.log(JSON.stringify(result));
    if (evidence && (process.env.CRM_TEST_VISUAL || process.env.CRM_TEST_COLD_LOAD || process.env.CRM_TEST_LOADED_TABS)) {
      const context = await browser.newContext();
      const performancePage = await context.newPage();
      await login(performancePage, fixture.logins.owner);
      const storageState = await context.storageState();
      await context.close();
      const target = new URL(fixture.currencyBoard, fixture.url).href;
      if (process.env.CRM_TEST_VISUAL) {
        const {captureVisualStates} = require(process.env.CRM_TEST_VISUAL);
        await captureVisualStates(chromium, {
          project: 'customer-suite', target, executablePath: process.env.CRM_TEST_CHROME,
          output: path.join(evidence, 'visual'), content: '.retention-filters', control: '.retention-filters form button', storageState,
        });
      }
      if (process.env.CRM_TEST_COLD_LOAD) {
        const {measureColdLoads} = require(process.env.CRM_TEST_COLD_LOAD);
        await measureColdLoads(browser, {
          project: 'customer-suite', target, selector: '.retention-filters', output: path.join(evidence, 'cold-load.json'), storageState,
        });
        await measureColdLoads(browser, {
          project: 'customer-suite', target: new URL(fixture.billPath + '#subscription-bill', fixture.url).href,
          selector: '#subscription-bill-title', output: path.join(evidence, 'locked-bill-cold-load.json'), storageState,
        });
      }
      if (process.env.CRM_TEST_LOADED_TABS) {
        const {measureLoadedTabs} = require(process.env.CRM_TEST_LOADED_TABS);
        const panel = 'details:has(input[name=action][value="retention.follow"])';
        for (const width of [1440, 390]) {
          const loaded = await browser.newPage({viewport: {width, height: 844}, storageState});
          try {
            await loaded.goto(fixture.url + fixture.casePath);
            await measureLoadedTabs(loaded, {
              project: 'customer-suite', output: path.join(evidence, `retention-action-${width}.json`),
              switches: [{
                label: '展开已加载的续约跟进表单',
                control: panel + ' > summary',
                feedback: panel + ' .form-grid',
                prepare: async page => {
                  if (await page.locator(panel).getAttribute('open') !== null) {
                    await page.locator(panel + ' > summary').click();
                  }
                },
              }],
            });
          } finally {
            await loaded.context().close();
          }
        }
      }
    }
  } finally {
    await browser.close();
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
