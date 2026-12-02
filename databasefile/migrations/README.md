# Database migrations

Apply these SQL files once to each existing application database, in filename order, before deploying the matching PHP changes. They are not executed automatically by the application. Use a fresh database backup first.

- `20261201_accounting_period_closures.sql` adds the period lock and fiscal-year snapshot tables used by journal posting and year close.
- `20261201_customer_card_payment_method.sql` enables customer card payments.
- `20261201_link_shop_orders_to_customer_orders.sql` links approved portal orders to their invoice/order records.
- `20261201_purchase_basket_dual_currency.sql` adds the YER/SAR total columns used by purchase basket creation and editing.
- `20261201_seed_accounting_defaults.sql` inserts safe starter accounts, mappings, categories, customer types, cities, statuses, and the audited YER base-currency defaults. Existing accounting mappings are kept.
- `20261202_accounting_setup_and_report_indexes.sql` adds optional query indexes for setup readiness and journal statements.

For a local XAMPP checkout, create a fresh database dump first, then apply these files in the order above using `C:\\xampp\\mysql\\bin\\mysql.exe -u root DATABASE_NAME < migration.sql`. Do not apply the seed migration to a production database without reviewing its starter records and currency-setting updates. Confirm the accounting settings and opening capital entry in the UI after applying the migrations.
