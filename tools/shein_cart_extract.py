#!/usr/bin/env python3
"""Fetch a SHEIN shared cart through its mobile web page and emit normalized JSON."""

import asyncio
import json
import os
import re
import sys
from urllib.parse import urlparse

from playwright.async_api import async_playwright
from shein_cart_parser import extract_cart_display_metadata, extract_quantity, explicit_quantity, split_attributes


ALLOWED_HOSTS = {"onelink.shein.com", "m.shein.com", "ar.shein.com"}
MOBILE_UA = (
    "Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36"
)


def fail(message: str, status: str = "error") -> dict:
    return {"success": False, "status": status, "message": message}


def safe_image_url(value):
    if not isinstance(value, str) or not value:
        return None
    url = "https:" + value if value.startswith("//") else value
    parsed = urlparse(url)
    if parsed.scheme != "https" or parsed.hostname not in {"img.ltwebstatic.com", "img.shein.com"}:
        return None
    return url


def to_item(product):
    goods_sn = str(product.get("goods_sn") or "").strip()
    sku_code = str(product.get("sku_code") or "").strip()
    goods_id = str(product.get("goods_id") or "").strip()
    title = str(product.get("goods_name") or "").strip()
    if not goods_sn or not sku_code or not goods_id or not title:
        return None
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,100}", goods_sn):
        return None
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,100}", sku_code):
        return None
    attrs = split_attributes(product.get("goodsAttr"))
    display = extract_cart_display_metadata(product)
    try:
        price = float(product.get("salePrice", {}).get("amount"))
    except (TypeError, ValueError, AttributeError):
        price = None
    if price is None or price < 0:
        return None
    try:
        original_price = float(product.get("retailPrice", {}).get("amount"))
    except (TypeError, ValueError, AttributeError):
        original_price = price
    if original_price < price:
        original_price = price
    sold_out = bool(product.get("soldOutStatus"))
    return {
        "title": title[:500],
        "goods_sn": goods_sn,
        "sku_code": sku_code,
        "color": attrs["color"],
        "size": attrs["size"],
        "attributes": attrs["details"],
        "seller_name": display["seller_name"],
        "short_note": display["short_note"],
        "quantity": extract_quantity(product),
        "quantity_available": explicit_quantity(product) is not None,
        "unit_price_sar": round(price, 2),
        "original_unit_price_sar": round(original_price, 2),
        "unit_discount_sar": round(max(0, original_price - price), 2),
        "availability": "sold_out" if sold_out else "available",
        "product_url": f"https://ar.shein.com/p-{goods_id}.html",
        "image_url": safe_image_url(product.get("goods_img")),
    }


async def extract(url: str) -> dict:
    parsed = urlparse(url)
    if parsed.scheme != "https" or parsed.hostname not in ALLOWED_HOSTS:
        return fail("رابط SHEIN غير صالح أو غير مدعوم")

    api_payload = None
    api_status = None
    async with async_playwright() as p:
        executable = os.environ.get("YAMAN_CHROME_BIN")
        if not executable:
            candidates = [
                r"C:\Program Files\Google\Chrome\Application\chrome.exe",
                r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
                "/usr/bin/google-chrome",
                "/usr/bin/chromium",
            ]
            executable = next((candidate for candidate in candidates if os.path.isfile(candidate)), None)
        browser = await p.chromium.launch(headless=True, executable_path=executable)
        try:
            context = await browser.new_context(
                user_agent=MOBILE_UA,
                viewport={"width": 390, "height": 844},
                device_scale_factor=3,
                is_mobile=True,
                has_touch=True,
                locale="ar-SA",
            )
            page = await context.new_page()

            async def capture(response):
                nonlocal api_payload, api_status
                if "/bff-api/order/cart/share/landing" not in response.url:
                    return
                api_status = response.status
                try:
                    api_payload = await response.json()
                except Exception:
                    api_payload = None

            page.on("response", capture)
            await page.goto(url, wait_until="domcontentloaded", timeout=60000)
            try:
                await page.wait_for_load_state("networkidle", timeout=30000)
            except Exception:
                pass
            # Wait for SHEIN's client-side cart API; scroll to trigger lazy images.
            for _ in range(10):
                if api_payload is not None:
                    break
                await page.wait_for_timeout(1000)
                await page.evaluate("window.scrollBy(0, Math.max(window.innerHeight, 650))")
            await page.wait_for_timeout(2500)
            if api_payload is None:
                body = (await page.locator("body").inner_text()).lower()
                if any(word in body for word in ("captcha", "verify you are human", "robot")):
                    return fail("عرضت SHEIN تحققًا آليًا ولم تسمح بتحميل السلة", "blocked")
                if any(word in body for word in ("expired", "no longer available", "انتهى", "غير متاح")):
                    return fail("رابط السلة منتهي أو لم يعد متاحًا")
                return fail(f"لم تصل استجابة بيانات السلة من SHEIN (HTTP {api_status or 'غير متاح'})")

            if api_status != 200 or str(api_payload.get("code")) != "0":
                msg = str(api_payload.get("msg") or "تعذر تحميل السلة من SHEIN")
                return fail(msg[:300])
            info = api_payload.get("info") or {}
            raw_products = info.get("normalProducts") or []
            items = [item for item in (to_item(p) for p in raw_products) if item]
            if not items:
                if info.get("allProductUnavailable") == "1":
                    return fail("كل منتجات السلة غير متاحة")
                return fail("استجابة SHEIN لم تحتوِ على منتجات قابلة للاستخراج")
            if len(items) != len(raw_products):
                return fail("بعض المنتجات في السلة ناقصة البيانات المطلوبة؛ لم يتم استيراد سلة جزئية")
            total_sar = round(sum(item["unit_price_sar"] * item["quantity"] for item in items), 2)
            total_original_sar = round(sum(item["original_unit_price_sar"] * item["quantity"] for item in items), 2)
            return {
                "success": True,
                "final_url": page.url,
                "currency": "SAR",
                "item_count": sum(item["quantity"] for item in items),
                "product_count": len(items),
                "cart_total_sar": total_sar,
                "cart_original_total_sar": total_original_sar,
                "product_discount_sar": round(total_original_sar - total_sar, 2),
                "items": items,
            }
        finally:
            await browser.close()


def main():
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")
    try:
        request = json.load(sys.stdin)
        result = asyncio.run(asyncio.wait_for(extract(str(request.get("url") or "")), timeout=55))
    except asyncio.TimeoutError:
        result = fail("انتهت مهلة جلب سلة SHEIN بعد 55 ثانية؛ حاول مرة أخرى")
    except Exception as exc:
        result = fail(f"تعذر تشغيل مستخرج سلة SHEIN: {type(exc).__name__}")
    sys.stdout.write(json.dumps(result, ensure_ascii=False, separators=(",", ":")))


if __name__ == "__main__":
    main()
