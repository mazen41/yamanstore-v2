"""Small pure helpers for normalizing SHEIN shared-cart product data."""

import re


QUANTITY_FIELDS = (
    "quantity", "qty", "goods_num", "goodsNum", "goods_count", "goodsCount",
    "buy_num", "buyNum", "buy_quantity", "buyQuantity", "product_num", "productNum",
)


def explicit_quantity(product):
    """Return an explicit positive integer quantity, or None when unavailable."""
    if not isinstance(product, dict):
        return None
    candidates = [product]
    for key in ("skuInfo", "sku_info", "goodsInfo", "goods_info", "productInfo", "product_info"):
        nested = product.get(key)
        if isinstance(nested, dict):
            candidates.append(nested)
    for candidate in candidates:
        for field in QUANTITY_FIELDS:
            value = candidate.get(field)
            if value is None or isinstance(value, bool):
                continue
            match = re.fullmatch(r"\s*(\d+)\s*", str(value))
            if match:
                parsed = int(match.group(1))
                if parsed > 0:
                    return parsed
    return None


def extract_quantity(product):
    """Return the explicit quantity or one; callers can separately test availability."""
    return explicit_quantity(product) or 1


def split_attributes(value):
    """Keep the full attribute text while exposing the usual color and size."""
    text = str(value or "").strip()
    parts = [part.strip() for part in text.split(" / ") if part.strip()]
    return {
        "color": parts[0] if parts else None,
        "size": parts[1] if len(parts) > 1 else None,
        "details": text or None,
    }


def extract_cart_display_metadata(product):
    """Return only seller and short-note text actually supplied by SHEIN."""
    if not isinstance(product, dict):
        return {"seller_name": None, "short_note": None}

    seller_name = None
    for field in ("sellerName", "seller_name", "storeName", "store_name", "mallName", "shopName"):
        value = product.get(field)
        if isinstance(value, str) and value.strip():
            seller_name = value.strip()[:255]
            break

    notes = []
    tags = product.get("actTags")
    if not isinstance(tags, list):
        tags = [product.get("actTag")]
    for tag in tags:
        if not isinstance(tag, dict) or str(tag.get("actionDataTagShow", "1")) != "1":
            continue
        value = tag.get("tagName")
        if isinstance(value, str) and value.strip():
            notes.append(value.strip())

    tips = product.get("productTips")
    if isinstance(tips, list):
        for tip in tips:
            value = tip if isinstance(tip, str) else (tip.get("text") or tip.get("content") if isinstance(tip, dict) else None)
            if isinstance(value, str) and value.strip():
                notes.append(value.strip())

    if product.get("soldOutStatus") is True and not notes:
        notes.append("نفدت الكمية")
    # Preserve order while avoiding duplicate API labels.
    short_note = " · ".join(dict.fromkeys(notes)) or None
    return {"seller_name": seller_name, "short_note": short_note[:255] if short_note else None}
