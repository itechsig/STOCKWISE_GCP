<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Excel source files
    |--------------------------------------------------------------------------
    | Folder containing the 9 company Excel files (see docs/excel-data-mapping.md).
    | Default: the repo root (one level above the Laravel app). Override with
    | STOCKWISE_IMPORT_PATH in .env, e.g. storage/app/private/imports.
    */

    'import_path' => env('STOCKWISE_IMPORT_PATH', dirname(base_path())),

    'files' => [
        'ppb_ri' => '1. PPB - RI.xlsx',
        'npbg' => '2. NPBG.xlsx',
        'borrow_lend' => '3. Tracking Borrow & Lend.xlsx',
        'stpp' => '4. Tracking STPP.xlsx',
        'ban_luar' => '5. Tracking Ban Luar.xlsx',
        'maintenance' => '6. Tracking Maintenance Assets.xlsx',
        'manufaktur' => '7. Tracking Manufaktur & Assembly.xlsx',
        'pengembalian_bekas' => '8. Tracking Pengembalian Bekas.xlsx',
        'master' => 'DATA.xlsx',
    ],

    /*
    |--------------------------------------------------------------------------
    | Calculation engine parameters (docs/calculation-engine.md)
    |--------------------------------------------------------------------------
    */

    'engine' => [
        'lead_time_threshold_fallback' => (int) env('STOCKWISE_LT_THRESHOLD_FALLBACK', 14),
        'reservation_expiry_days' => (int) env('STOCKWISE_RESERVATION_EXPIRY_DAYS', 14),
    ],

    /*
    |--------------------------------------------------------------------------
    | Office network — validasi lokasi permintaan barang berdasarkan IP
    |--------------------------------------------------------------------------
    | Daftar IP / CIDR yang dianggap "jaringan kantor". Isi IP publik kantor
    | di STOCKWISE_OFFICE_IP_RANGES (pisahkan koma), mis. "103.10.20.0/24,103.10.21.5".
    | Default sudah mencakup jaringan lokal (LAN / localhost) untuk pengujian.
    */
    // Proxies that may tell the visitor's IP (App\Http\Middleware\TrustProxies). Here loopback (Cloudflare Tunnel);
    // on Google Cloud behind its load balancer e.g. "35.191.0.0/16,130.211.0.0/22" (Google's balancer ranges).
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('STOCKWISE_TRUSTED_PROXIES', '127.0.0.1,::1'))))),

    'office' => [
        'ip_ranges' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'STOCKWISE_OFFICE_IP_RANGES',
                '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16'
            ))
        ))),
    ],

    // the address shared links start with (request form, Cek Permintaan); empty = the server's LAN address
    'share_url' => env('STOCKWISE_SHARE_URL', ''),

    // the flag file that takes STOCKWISE off the internet (BlockPublicTunnel); empty = storage/framework/public-access-off
    'public_access_flag' => env('STOCKWISE_PUBLIC_ACCESS_FLAG', ''),
    // STOCKWISE stock is set to Accurate's qty after every sync (ACCURATE_SYNC
    // movements) while Accurate is the system of record — user decision 2026-09-26.
    'stock_follows_accurate' => (bool) env('STOCKWISE_STOCK_FOLLOWS_ACCURATE', true),

    // Goods STOCKWISE itself issues (Request Barang handed out) and receives (manual RI) change the stock
    // on top of Accurate's qty — counted from this moment (UTC, as stored: 10:00 WIB, when the Request Barang
    // fulfilment went live), so manual RI made before it never move stock. See App\Services\Inventory\StockwiseNet.
    'stockwise_ledger_since' => env('STOCKWISE_LEDGER_SINCE', '2026-10-23 03:00:00'),

    /*
    | Lifetime of a human login token (hours). 0 = never expires (not recommended).
    */
    'login_token_ttl_hours' => (int) env('STOCKWISE_LOGIN_TOKEN_TTL_HOURS', 12),

    /*
    | Google Chrome on this server, used headless to turn the printable Kartu
    | Stock into a PDF (App\Services\Inventory\StockCardService::pdf()).
    */
    'chrome_path' => env('STOCKWISE_CHROME_PATH', 'C:/Program Files/Google/Chrome/Application/chrome.exe'),

    // Important Request: largest file per upload (MB); sent in chunks, so the PHP upload limit does not cap it
    'important_request_max_mb' => (int) env('IMPORTANT_REQUEST_MAX_MB', 20),

    /*
    | The warehouse is the only door: goods leave only through Item Request → Delivery Order (NPBG). A Delivery
    | Order typed by hand (without an Item Request) is closed; one already submitted is still decided as before.
    | Kept as a switch only so the old flow's tests can still exercise those pending documents.
    */
    'manual_npbg' => (bool) env('STOCKWISE_MANUAL_NPBG', false),

    /*
    | A counted receipt (1 KG = n PCS) this far from the average of the receipts before it is shown for review, once
    | there are that many of them. A warning only: it never changes or refuses the count.
    */
    'conversion_warn_pct' => (float) env('STOCKWISE_CONVERSION_WARN_PCT', 25),
    /*
    | Every STOCKWISE PO is made from the Purchase Information: the vendor and price the Direktur picked there. Off only
    | for the tests of the older quotation flow.
    */
    'po_requires_pi' => (bool) env('STOCKWISE_PO_REQUIRES_PI', true),
    'conversion_warn_min_receipts' => (int) env('STOCKWISE_CONVERSION_WARN_MIN', 3),

    /* cacert.pem for calls to other servers, where PHP has none (Laragon on the office PC). Empty = PHP's own. */
    'ca_bundle' => env('STOCKWISE_CA_BUNDLE', ''),

    /* The office, for the App Launcher's weather: used by every device within office_km of it, and by one that gives no location. */
    'weather' => [
        'lat' => (float) env('WEATHER_LAT', -7.4597),
        'lon' => (float) env('WEATHER_LON', 112.7432),
        'place' => env('WEATHER_PLACE', 'Rangkah Kidul, Sidoarjo'),
        'office_km' => (float) env('WEATHER_OFFICE_KM', 25),
    ],

    /*
    | The letterhead on documents for customers (the Sales Quotation link, its PDF and print).
    | An empty line is left out.
    */
    'company' => [
        'name' => env('COMPANY_NAME', 'PT SURYA INTI GAS'),
        'address' => env('COMPANY_ADDRESS', ''),
        'phone' => env('COMPANY_PHONE', ''),
        'email' => env('COMPANY_EMAIL', ''),
        'website' => env('COMPANY_WEBSITE', ''),
    ],
];
