"""Run against the isolated MySQL fixture created by tests/asset-service.php."""
import json
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright


fixture = json.loads(Path(os.environ["CRM_FIELD_BROWSER_FIXTURE"]).read_text(encoding="utf-8"))
base = os.environ["CRM_TEST_URL"]
workbench = f"{base}/?company={fixture['company']}&view=field-service"


def login(browser, role, width):
    page = browser.new_page(viewport={"width": width, "height": 900})
    page.goto(base)
    page.get_by_label("工作邮箱").fill(f"{role}.{fixture['tag']}@example.test")
    page.get_by_label("密码", exact=True).fill(fixture["password"])
    page.get_by_role("button", name="登录").click()
    expect(page.get_by_role("button", name="退出", exact=True)).to_be_visible()
    page.goto(workbench)
    return page


def editor(page, name):
    details = page.locator("details").filter(has=page.get_by_text(name, exact=True)).first
    details.locator("summary").click()
    return details


def flow(browser, width, appointment_hour):
    customer, dispatch, engineer, renewal, outsider = [
        login(browser, role, width) for role in ("alice", "duty", "engineer", "renewals", "other")
    ]
    form = editor(customer, "按设备报修")
    form.get_by_label("设备序列号").select_option(str(fixture["asset"]))
    form.get_by_label("故障名称").fill(f"浏览器验收 {width}")
    form.get_by_label("故障现象").fill("电机异响，需要上门检查。")
    form.get_by_role("button", name="提交报修").click()
    expect(customer.get_by_role("heading", name=f"浏览器验收 {width}", exact=False)).to_be_visible()
    url = customer.url
    ticket = parse_qs(urlsplit(url).query)["id"][0]
    form = editor(customer, "补充报修资料")
    form.get_by_label("补充说明").fill("设备铭牌可见。")
    form.get_by_role("button", name="保存补件").click()
    dispatch.goto(url)
    form = editor(dispatch, "安排上门")
    form.get_by_label("预约开始时间（含时区）").fill(f"2027-03-17T{appointment_hour:02d}:00:00Z")
    form.get_by_label("预约结束时间（含时区）").fill(f"2027-03-17T{appointment_hour+1:02d}:00:00Z")
    form.get_by_role("button", name="确认预约").click()
    expect(dispatch.get_by_role("heading", name="第 1 次上门", exact=False)).to_be_visible()
    engineer.goto(url)
    form = editor(engineer, "现场签到")
    form.get_by_label("签到地点").fill("现场机房")
    form.get_by_role("button", name="签到").click()
    form = editor(engineer, "交回完工清单")
    form.get_by_label("工作分钟").fill("60")
    form.get_by_label("维修结果").fill("接头已更换，试运行通过。")
    form.get_by_role("button", name="增加备件").click()
    form.get_by_label("备件名称").fill("接头")
    form.get_by_label("数量").fill("2")
    form.get_by_label("单价").fill("30.00")
    form.get_by_role("button", name="提交完工").click()
    customer.goto(url)
    editor(customer, "签收完工清单").get_by_role("button", name="确认签收").click()
    expect(customer.locator("p").filter(has_text="已签收 · 设备")).to_be_visible()
    download = customer.get_by_role("link", name="导出本单服务记录").get_attribute("href")
    assert ticket in customer.request.get(base + download).text()
    assert outsider.request.get(base + download).status == 404
    renewal.goto(url)
    expect(renewal.get_by_role("heading", name=f"浏览器验收 {width}", exact=False)).to_be_visible()
    renewal.goto(workbench)
    renewal.get_by_label("合同编号", exact=True).fill(str(fixture["agreement"]))
    renewal.get_by_role("button", name="查看复盘").click()
    form = editor(renewal, "把本次复盘附入续约案件")
    form.get_by_label("续约案件编号").fill(str(fixture["renewal"]))
    form.get_by_role("button", name="附入续约").click()
    renewal.goto(f"{base}/?company={fixture['company']}&view=renewals&id={fixture['renewal']}")
    expect(renewal.get_by_role("heading", name="现场服务复盘")).to_be_visible()
    for page in (customer, dispatch, engineer, renewal):
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth"), page.url
    print(f"Chrome {width}px ticket #{ticket}: portal, appointment, work, signature, export, denied export and renewal verified")
    for page in (customer, dispatch, engineer, renewal, outsider):
        page.context.close()


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel="chrome")
    flow(browser, 1440, 3)
    flow(browser, 390, 5)
    browser.close()
