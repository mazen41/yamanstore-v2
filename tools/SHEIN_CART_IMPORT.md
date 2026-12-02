# SHEIN cart import runtime

The order form calls `tools/shein_cart_extract.py` through PHP. The extractor needs Python 3, Playwright, and a Chromium-compatible browser.

Install the Python dependency and browser for the same account that runs Apache:

```powershell
python -m pip install -r tools/requirements-shein-cart.txt
python -m playwright install chromium
```

PHP uses `python` from its `PATH` by default. If Apache cannot see that Python installation, set `YAMAN_PYTHON_BIN` to the full path of its `python.exe`. Set `YAMAN_CHROME_BIN` to an installed Chrome or Edge executable when the Playwright-managed browser is not installed. The account running Apache also needs write access to `uploads/orders/images/`.
