"""Small pure helpers for normalizing SHEIN shared-cart product data."""

import re


QUANTITY_FIELDS = (
    "quantity", "qty", "num", "count", "goods_num", "goodsNum", "goods_count", "goodsCount",
    "buy_num", "buyNum", "buy_quantity", "buyQuantity", "buy_count", "buyCount",
    "product_num", "productNum", "product_quantity", "productQuantity",
    "cart_quantity", "cartQuantity", "sku_quantity", "skuQuantity",
    "item_count", "itemCount", "item_num", "itemNum", "quantity_num", "quantityNum",
    "purchase_num", "purchaseNum", "order_num", "orderNum", "selected_num", "selectedNum",
)

# Keys that look quantity-ish but mean stock/limits, never the cart quantity.
_QUANTITY_KEY_EXCLUDES = ("stock", "inventory", "max", "min", "limit", "remain", "available_num", "sold")


def _quantity_value(value):
    if isinstance(value, dict):
        for key in ("value", "amount", "num", "quantity"):
            if key in value:
                return _quantity_value(value[key])
        return None
    if value is None or isinstance(value, bool):
        return None
    match = re.fullmatch(r"\s*(\d+)\s*", str(value))
    if match:
        parsed = int(match.group(1))
        if parsed > 0:
            return parsed
    return None


def explicit_quantity(product):
    """Return an explicit positive integer quantity, or None when unavailable.

    The shared-cart payload carries the quantity under varying field names
    (``num`` in the current landing payload); missing every alias made the
    UI claim "quantity unavailable" on rows whose quantity came back as 1.
    Search the product and its nested info dicts, known aliases first, then
    any quantity-like key that is not a stock/limit figure.
    """
    if not isinstance(product, dict):
        return None
    candidates = [product]
    seen = {id(product)}
    queue = [product]
    while queue and len(candidates) < 40:
        current = queue.pop(0)
        for nested in current.values():
            if isinstance(nested, dict) and id(nested) not in seen:
                seen.add(id(nested))
                candidates.append(nested)
                queue.append(nested)
    for candidate in candidates:
        for field in QUANTITY_FIELDS:
            if field in candidate:
                parsed = _quantity_value(candidate[field])
                if parsed is not None:
                    return parsed
    for candidate in candidates:
        for key, value in candidate.items():
            lowered = str(key).lower()
            if any(word in lowered for word in _QUANTITY_KEY_EXCLUDES):
                continue
            if "quant" in lowered or lowered.endswith("_num") or lowered.endswith("num"):
                parsed = _quantity_value(value)
                if parsed is not None:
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
