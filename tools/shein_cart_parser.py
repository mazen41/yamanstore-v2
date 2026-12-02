"""Small pure helpers for normalizing SHEIN shared-cart product data."""

import re


QUANTITY_FIELDS = (
    "quantity", "qty", "goods_num", "goodsNum", "goods_count", "goodsCount",
    "buy_num", "buyNum", "buy_quantity", "buyQuantity", "product_num", "productNum",
)


def extract_quantity(product):
    """Return an explicit positive integer quantity, defaulting only when absent."""
    if not isinstance(product, dict):
        return 1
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
    return 1


def split_attributes(value):
    """Keep the full attribute text while exposing the usual color and size."""
    text = str(value or "").strip()
    parts = [part.strip() for part in text.split(" / ") if part.strip()]
    return {
        "color": parts[0] if parts else None,
        "size": parts[1] if len(parts) > 1 else None,
        "details": text or None,
    }
