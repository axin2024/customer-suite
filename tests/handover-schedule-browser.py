"""Check the delivery commitments and original issue references through the assigned role."""

import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


base = os.environ["CRM_TEST_URL"]
url = base + os.environ["CRM_BROWSER_HANDOVER_PATH"]
first_delay = os.environ["CRM_BROWSER_HANDOVER_FIRST_DELAY"]
latest_delay = os.environ["CRM_BROWSER_HANDOVER_LATEST_DELAY"]
latest_issue = os.environ["CRM_BROWSER_HANDOVER_LATEST_ISSUE"]
dates = os.environ["CRM_BROWSER_HANDOVER_DATES"].split(",")
evidence = Path(sys.argv[1])
evidence.mkdir(exist_ok=True, parents=True)

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel="chrome")
    for width in (1440, 390):
        page = browser.new_page(viewport={"width": width, "height": 900})
        page.goto(url)
        page.get_by_label("工作邮箱").fill(os.environ["CRM_BROWSER_EMAIL"])
        page.get_by_label("密码").fill(os.environ["CRM_BROWSER_PASSWORD"])
        page.get_by_role("button", name="登录", exact=True).press("Enter")
        page.goto(url)
        milestones = page.get_by_role("region", name="交付里程碑")
        assert milestones.locator("ol time").all_text_contents() == dates
        assert [name.split(" #")[0] for name in milestones.locator("li strong").all_text_contents()] == [
            "客户资料交接", "确认实施权限", "实施培训", "生产演练",
        ]
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        milestones.screenshot(path=evidence / f"handover-schedule-{width}.png")
        milestones.get_by_role("link", name="查看 生产演练 的最近延期").press("Enter")
        pending = page.locator(f"#handover-delay-{latest_delay}")
        expect(pending).to_be_focused()
        expect(pending).to_contain_text(f"待确认 #{latest_issue}")
        expect(pending).to_contain_text("客户确认新演练窗口")
        expect(pending).not_to_contain_text("确认文档交付方式")
        expect(pending).not_to_contain_text("客户确认演练人员")
        earlier = page.locator(f"#handover-delay-{first_delay}")
        expect(earlier).to_contain_text("客户确认演练人员")
        expect(earlier).to_contain_text("处理结果 客户已确认原排班")
        pending.screenshot(path=evidence / f"handover-delay-{width}.png")
        page.close()
    browser.close()

print("FR-05 browser: ordered commitments, keyboard jump to the latest reschedule, and independent open and resolved issues at both widths.")
