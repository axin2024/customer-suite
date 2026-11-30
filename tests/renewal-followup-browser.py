import argparse
import hashlib
import hmac
import json
import os
import time
from datetime import datetime, timezone
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


def login(page, base, email, password):
    page.goto(base)
    page.get_by_label("工作邮箱").fill(email)
    page.get_by_label("密码", exact=True).fill(password)
    page.get_by_role("button", name="登录").click()
    expect(page.get_by_role("button", name="退出", exact=True)).to_be_visible()


def main():
    args = argparse.ArgumentParser()
    args.add_argument("fixture", type=Path)
    args.add_argument("evidence", type=Path)
    args = args.parse_args()
    base = os.environ["CRM_TEST_URL"]
    fixture = json.loads(args.fixture.read_text(encoding="utf-8"))
    args.evidence.mkdir(parents=True, exist_ok=True)
    link = f"{base}/?company={fixture['company']}&view=retention&month=2027-05"
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel="chrome")
        desktop = browser.new_context(viewport={"width": 1366, "height": 900})
        page = desktop.new_page()
        login(page, base, fixture["manager"], fixture["password"])
        page.goto(link)
        editor = page.locator("details").filter(has=page.get_by_text("新建规则", exact=True)).last
        editor.locator("summary").click()
        editor.get_by_label("规则编码").fill("browser-followup")
        editor.get_by_label("套餐编号（逗号分隔）").fill(str(fixture["plan"]))
        editor.get_by_label("触发条件").select_option("all")
        editor.get_by_role("button", name="保存草稿").click()
        expect(page.get_by_role("link", name="干跑预览 v1")).to_be_visible()
        page.get_by_role("link", name="干跑预览 v1").click()
        expect(page.get_by_role("heading", name="browser-followup v1 · 干跑预览")).to_be_visible()
        expect(page.locator('[aria-label="命中和排除的订阅"] table')).to_be_visible()
        page.screenshot(path=str(args.evidence / "followup-rules-desktop.png"), full_page=True)
        page.get_by_role("button", name="批准并发布 v1").click()
        expect(page.get_by_role("button", name="撤回 v1")).to_be_visible()
        page.get_by_role("button", name="扫描已发布规则").click()
        expect(page.get_by_text("本批新建 0 条跟进序列。", exact=True)).to_be_visible()
        desktop.close()

        mobile = browser.new_context(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
        owner = mobile.new_page()
        login(owner, base, fixture["owner"], fixture["password"])
        owner.goto(f"{link}&id={fixture['renewal']}")
        timeline = owner.locator("#renewal-followups")
        expect(timeline.get_by_role("heading", name="自动跟进与回复")).to_be_visible()
        expect(timeline.get_by_text("FUP-FIRST", exact=False)).to_be_visible()
        expect(timeline.get_by_text("客户回复待接管", exact=True)).to_be_visible()
        expect(timeline.get_by_text("已取消 · 收到客户回复", exact=True)).to_be_visible()
        expect(timeline.get_by_text("1950.00 CNY", exact=True)).to_be_visible()
        expect(owner.get_by_text("自动续约跟进规则", exact=True)).to_have_count(0)
        assert owner.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
        timeline.scroll_into_view_if_needed()
        owner.screenshot(path=str(args.evidence / "followup-case-mobile.png"), full_page=True)
        mobile.close()

        http = playwright.request.new_context(base_url=base)
        endpoint = "/renewal-followups/mail-reply"
        payload = json.dumps({
            "type": "message.replied",
            "event_id": "nonexistent-channel-probe",
            "idempotency_key": "a" * 64,
            "reference": "missing",
            "from": "fixture@example.test",
            "occurred_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        }, separators=(",", ":"))
        assert http.get(endpoint).status == 405
        headers = {"Content-Type": "application/json"}
        assert http.post(endpoint, data=payload, headers=headers).status == 401
        stamp = str(int(time.time()))
        secret = os.environ["CRM_RENEWAL_REPLY_SECRET"]
        signature = hmac.new(secret.encode(), f"{stamp}.{payload}".encode(), hashlib.sha256).hexdigest()
        signed = http.post(endpoint, data=payload, headers=headers | {
            "X-CRM-Timestamp": stamp, "X-CRM-Signature": f"sha256={signature}",
        })
        assert signed.status == 404 and signed.json()["error"] == "未找到渠道回执。", signed.text()
        http.dispose()
        browser.close()
    print("Browser verified manager rule editing, preview, publication and scanning; mobile owner receipt and active signed HTTP reply route.")


if __name__ == "__main__":
    main()
