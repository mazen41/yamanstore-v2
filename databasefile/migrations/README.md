# Database migrations

Apply these SQL files once to each existing application database, in filename order, before deploying the matching PHP changes. They are not executed automatically by the application. Use a fresh database backup first.

- `20261201_accounting_period_closures.sql` adds the period lock and fiscal-year snapshot tables used by journal posting and year close.
- `20261201_customer_card_payment_method.sql` enables customer card payments.
- `20261201_expense_usd_currency.sql` enables USD expenses.
- `20261201_link_shop_orders_to_customer_orders.sql` links approved portal orders to their invoice/order records.
- `20261201_purchase_basket_dual_currency.sql` adds the YER/SAR total columns used by purchase basket creation and editing.
- `20261201_seed_accounting_defaults.sql` inserts safe starter accounts, mappings, categories, customer types, cities, statuses, and the audited YER base-currency defaults. Existing accounting mappings are kept.
