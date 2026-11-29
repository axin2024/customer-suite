import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


def record(page, action, reason):
    panel = page.locator("details").filter(has_text="记录处理进度")
    summary = panel.locator("summary")
    summary.focus()
    summary.press("Enter")
    panel.get_by_label("操作").select_option(action)
    panel.get_by_label("处理说明").fill(reason)
    submit = panel.get_by_role("button", name="提交记录")
    submit.focus()
    submit.press("Enter")


base = os.environ["CRM_TEST_URL"]
ticket_url = base + os.environ["CRM_BROWSER_TICKET_PATH"]
evidence = Path(sys.argv[1])
evidence.mkdir(exist_ok=True, parents=True)
pause_reason = "等客户确认连接日志"

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel="chrome")
    for width, height in ((1440, 1000), (390, 844)):
        page = browser.new_page(viewport={"width": width, "height": height})
        page.goto(ticket_url)
        page.get_by_label("工作邮箱").fill(os.environ["CRM_BROWSER_EMAIL"])
        page.get_by_label("密码").fill(os.environ["CRM_BROWSER_PASSWORD"])
        page.get_by_role("button", name="登录", exact=True).click()
        page.goto(ticket_url)
        overview = page.get_by_role("region", name="生效前的支持请求")
        clocks = overview.get_by_role("region", name="服务时钟")
        expect(clocks.locator('[data-state="running"]')).to_have_count(2)
        expect(clocks.get_by_text("首次响应", exact=True)).to_be_visible()
        expect(clocks.get_by_text("解决", exact=True)).to_be_visible()

        record(page, "wait", pause_reason)
        expect(clocks.locator('[data-state="paused"]')).to_have_count(2)
        page.reload()
        expect(clocks.locator('[data-state="paused"]')).to_have_count(2)
        reason = clocks.get_by_text(pause_reason, exact=False)
        expect(reason).to_be_visible()
        page.get_by_text("追加办理记录", exact=True).evaluate("element => element.scrollIntoView()")
        assert page.evaluate("window.scrollY") > 0, width
        position = overview.bounding_box()
        assert abs(position["y"]) <= 1, (width, position)
        reason_position = reason.bounding_box()
        assert 0 <= reason_position["y"] < position["height"], (width, reason_position)
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        page.screenshot(path=evidence / f"ticket-clocks-paused-{width}.png")

        record(page, "resume", "客户提供日志，恢复计时")
        expect(clocks.locator('[data-state="running"]')).to_have_count(2)
        expect(clocks.get_by_text("暂停原因")).to_have_count(0)
        page.close()
    browser.close()

print("FR-06 browser: first response and resolution clocks pause, remain visible on scroll, and resume at both widths.")
