"""Check lead filters and the durable assignment receipt via the marketing workbench."""

import os
import sys
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright


base = os.environ["CRM_TEST_URL"]
leads_url = base + os.environ["CRM_BROWSER_LEADS_PATH"]
owner = os.environ["CRM_BROWSER_LEAD_OWNER"]
new_owner = os.environ["CRM_BROWSER_LEAD_NEW_OWNER"]
evidence = Path(sys.argv[1])
evidence.mkdir(exist_ok=True, parents=True)

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel="chrome")
    for width, name in ((1440, "桌面线索样例"), (390, "手机线索样例")):
        page = browser.new_page(viewport={"width": width, "height": 900})
        page.goto(leads_url)
        page.get_by_label("工作邮箱").fill(os.environ["CRM_BROWSER_EMAIL"])
        page.get_by_label("密码").fill(os.environ["CRM_BROWSER_PASSWORD"])
        page.get_by_role("button", name="登录", exact=True).press("Enter")
        page.goto(leads_url)
        page.get_by_role("link", name="全部状态", exact=True).press("Enter")
        filters = page.get_by_role("form", name="线索队列筛选")
        filters.get_by_label("任一触点来源").fill("web-form")
        filters.get_by_label("负责人编号").fill(owner)
        filters.get_by_role("button", name="筛选线索").press("Enter")
        expect(page.get_by_role("link", name="另一销售的线索")).to_have_count(0)
        expect(page.get_by_role("link", name="其他来源线索")).to_have_count(0)
        lead = page.get_by_role("link", name=name, exact=True)
        expect(lead).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        page.screenshot(path=evidence / f"lead-filter-{width}.png")
        lead.press("Enter")
        if width == 1440:
            expect(page.get_by_role("cell", name="field-expo", exact=True).first).to_be_visible()
        assign = page.locator("details").filter(has_text="分配或回收线索")
        assign.locator("summary").press("Enter")
        assign.get_by_label("销售编号（留空回收）").fill(new_owner)
        assign.get_by_label("原因").fill("按来源转交销售")
        assign.get_by_role("button", name="更新负责人").press("Enter")
        notice = page.get_by_role("status")
        expect(notice).to_contain_text(f"已分配给销售 #{new_owner}")
        expect(page.get_by_role("cell", name=f"线索接收销售 #{new_owner}", exact=True)).to_be_visible()
        notice.scroll_into_view_if_needed()
        page.screenshot(path=evidence / f"lead-assigned-{width}.png")
        page.reload()
        expect(page.get_by_role("cell", name=f"线索接收销售 #{new_owner}", exact=True)).to_be_visible()
        page.get_by_role("link", name="返回列表").press("Enter")
        returned = parse_qs(urlsplit(page.url).query)
        assert (returned["state"], returned["source"], returned["owner"]) == (["all"], ["web-form"], [owner])
        expect(page.get_by_role("link", name=name, exact=True)).to_have_count(0)
        filters.get_by_label("负责人编号").fill(new_owner)
        filters.get_by_role("button", name="筛选线索").press("Enter")
        expect(page.get_by_role("link", name=name, exact=True)).to_be_visible()
        page.close()
    browser.close()

print("FR-02 browser: exact source and owner filtering, assignment receipt, refreshed owner, and original filter return at both widths.")
