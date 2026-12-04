<?php

// Per-client branding. Every value comes from .env; there are no brand defaults in code.
return [
    'name' => env('BRAND_NAME', ''),
    'short' => env('BRAND_SHORT', ''),
    // Synthetic-email domain: walkin.<domain>, ketoan.<domain>, system.<domain>.
    'email_domain' => env('BRAND_EMAIL_DOMAIN', ''),
    // Display name of the in-house partner (compared upper-cased).
    'inhouse_partner_name' => env('INHOUSE_PARTNER_NAME', ''),
    'inhouse_user_email' => env('INHOUSE_USER_EMAIL', ''),
    // Prefix of the bank transfer note (<prefix> <order code>).
    'payment_note_prefix' => env('PAYMENT_NOTE_PREFIX', ''),
    // Lower-case User-Agent prefix of the native mobile app.
    'mobile_ua_prefix' => env('MOBILE_APP_UA_PREFIX', ''),
    'accountant_url' => rtrim((string) env('ACCOUNTANT_URL', ''), '/'),
    // Bank account shown on VietQR for walk-in orders (RetailChannelConfig default).
    'bank_name' => env('BRAND_BANK_NAME', ''),
    'bank_code' => env('BRAND_BANK_CODE', ''),
    'bank_account_number' => env('BRAND_BANK_ACCOUNT_NUMBER', ''),
    'bank_account_name' => env('BRAND_BANK_ACCOUNT_NAME', ''),
    'admin_url' => rtrim((string) env('ADMIN_URL', ''), '/'),
    // System owner (same key as the accountant app). Empty = nobody is treated as the owner.
    'owner_user_email' => env('OWNER_USER_EMAIL', ''),
    // Staff account that receives the monthly selected-customer revenue report by default. Empty = no default recipient.
    'revenue_report_admin_email' => env('REVENUE_REPORT_ADMIN_EMAIL', ''),
    // Staff account that hears / resolves / sends each department's speaker reminders. Empty = nobody.
    'department_reminder_emails' => [
        'go' => env('DEPT_REMIND_GO_EMAIL', ''),
        'khung_t' => env('DEPT_REMIND_KHUNG_T_EMAIL', ''),
        'album' => env('DEPT_REMIND_ALBUM_EMAIL', ''),
        'print_trung' => env('DEPT_REMIND_PRINT_EMAIL', ''),
    ],
    // Comma-separated usernames that work both the wood ("go") and T-frame departments. Empty = none.
    'go_and_khung_t_usernames' => array_values(array_filter(array_map('trim', explode(',', (string) env('GO_KHUNG_T_USERNAMES', ''))))),
    // Comma-separated (lower-case) workshop kiosk usernames whose older admin tokens survive a new login. Empty = none.
    'workshop_kiosk_usernames' => array_values(array_filter(array_map(fn ($u) => mb_strtolower(trim($u)), explode(',', (string) env('WORKSHOP_KIOSK_USERNAMES', ''))))),
    // Comma-separated (lower-case) counter usernames with counter rights without the counter role. Empty = role only.
    'counter_staff_usernames' => array_values(array_filter(array_map(fn ($u) => mb_strtolower(trim($u)), explode(',', (string) env('COUNTER_STAFF_USERNAMES', ''))))),
    // Comma-separated (lower-case) usernames allowed into supply orders without a matching role. Empty = roles only.
    'supply_order_usernames' => array_values(array_filter(array_map(fn ($u) => mb_strtolower(trim($u)), explode(',', (string) env('SUPPLY_ORDER_USERNAMES', ''))))),
];
