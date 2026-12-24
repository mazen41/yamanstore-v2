import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
from shein_cart_parser import extract_cart_display_metadata, extract_quantity, explicit_quantity, split_attributes


class SheinCartParserTest(unittest.TestCase):
    def test_extracts_quantities_three_and_two_and_calculates_lines(self):
        products = [
            {"goods_sn": "SKU-A", "quantity": "3", "salePrice": {"amount": "10.25"}},
            {"goods_sn": "SKU-B", "goodsInfo": {"goods_num": 2}, "salePrice": {"amount": "7.50"}},
        ]
        quantities = [extract_quantity(item) for item in products]
        line_totals = [round(float(item["salePrice"]["amount"]) * qty, 2) for item, qty in zip(products, quantities)]

        self.assertEqual(quantities, [3, 2])
        self.assertEqual(line_totals, [30.75, 15.00])
        self.assertEqual(sum(line_totals), 45.75)
        self.assertEqual(len(products), 2, "identical products remain separate rows")

    def test_missing_shared_link_quantity_defaults_to_one(self):
        self.assertEqual(extract_quantity({"goods_sn": "SKU"}), 1)
        self.assertIsNone(explicit_quantity({"goods_sn": "SKU"}))
        self.assertEqual(explicit_quantity({"goods_sn": "SKU", "quantity": "3"}), 3)

    def test_quantity_aliases_from_shared_cart_payload(self):
        # Current landing payload: quantity under "num", value 1 -> no hint.
        self.assertEqual(explicit_quantity({"goods_sn": "SKU", "num": 1}), 1)
        self.assertEqual(explicit_quantity({"goods_sn": "SKU", "cartInfo": {"productQuantity": "2"}}), 2)
        self.assertEqual(explicit_quantity({"goods_sn": "SKU", "quantity": {"value": 3}}), 3)
        # Stock figures are not the cart quantity.
        self.assertIsNone(explicit_quantity({"goods_sn": "SKU", "stock_num": 50, "max_buy_num": 5}))

    def test_attributes_preserve_color_size_and_remaining_details(self):
        self.assertEqual(
            split_attributes("أزرق / L / تفاصيل إضافية"),
            {"color": "أزرق", "size": "L", "details": "أزرق / L / تفاصيل إضافية"},
        )

    def test_shein_display_metadata_uses_only_visible_api_fields(self):
        self.assertEqual(
            extract_cart_display_metadata({
                "storeName": "MAYBEESALE",
                "actTag": {"actionDataTagShow": "1", "tagName": "أقل من 85% مدفوع"},
                "productTips": [{"text": "ينفد قريباً"}],
            }),
            {"seller_name": "MAYBEESALE", "short_note": "أقل من 85% مدفوع · ينفد قريباً"},
        )
        self.assertEqual(
            extract_cart_display_metadata({
                "store_code": "1860200689",
                "actTag": {"actionDataTagShow": "0", "tagName": "hidden tag"},
                "soldOutStatus": False,
            }),
            {"seller_name": None, "short_note": None},
        )


if __name__ == "__main__":
    unittest.main()
