# Delegate sorting portal manual tests

Run these checks on staging after applying `databasefile/migrations/20261203_delegate_sorting_portal.sql`.

1. With a normal portal customer whose delegate flag is off, confirm **فرز عملائي** is absent from desktop and mobile navigation. Open `sorting_portal.php?token=...` directly and confirm HTTP 403.
2. Enable **تفعيل ميزة الفرز للمندوب** for a staging test customer, open the portal, and confirm the sorting page shows its empty state.
3. Add a delegate customer and two valid SHEIN basket links. Confirm both links appear and can be edited or removed.
4. Fetch both links. Confirm each link gets its own products and that SKU, quantity, name, image, and unit price match the SHEIN import data.
5. Confirm list counters are piece counts: total equals `SUM(qty)`, sorted equals `SUM(qty WHERE is_sorted=1)`, and remaining equals total minus sorted.
6. Scan/enter valid SKUs. Confirm matching items are marked sorted without a reload, counters change by each item quantity, and the **مفروز** tab shows the item. Exercise the camera scanner where supported.
7. Enter an SKU that exists under another delegate. Confirm **غير موجود في طلبات هذا العميل** and verify no other delegate's item changes.
8. Fetch the same link again after sorting some items. Confirm sorted rows remain sorted and only the link's unsorted rows are replaced.
9. Before and after fetch/sort, compare order, journal, stock, and product record counts. Confirm no row was created or changed by this feature.

All POST forms/endpoints require the portal CSRF token. Use only staging test accounts and basket links during this procedure.
