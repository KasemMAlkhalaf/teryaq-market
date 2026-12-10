<?php

/*
 * Marketplace-wide settings. Values that admins change at runtime (per
 * seller commission, delivery prices) live in the database; these are the
 * defaults and the things that need a deploy to change.
 */
return [
    // ISO 4217 code and how many minor units it has. All money columns are
    // integers in minor units (SYP: 2, so 149,000.00 SYP = 14900000).
    'currency' => env('MARKET_CURRENCY', 'SYP'),
    'currency_minor_units' => 2,

    // Default seller commission in basis points (800 = 8%).
    'default_commission_bp' => (int) env('MARKET_DEFAULT_COMMISSION_BP', 800),

    // One-time SMS codes (phone verification, password recovery).
    'verification' => [
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'resend_seconds' => 60,
        'max_per_hour' => 5,
    ],

    'sellers' => [
        'max_stores' => (int) env('MARKET_MAX_STORES_PER_SELLER', 3),
        'max_documents' => 10,
    ],

    // Delivery until zones arrive (Phase 7): per store, by city. Minor units.
    'delivery' => [
        'same_city_minor' => (int) env('MARKET_DELIVERY_SAME_CITY_MINOR', 1_000_000),   // 10,000 SYP
        'other_city_minor' => (int) env('MARKET_DELIVERY_OTHER_CITY_MINOR', 2_500_000), // 25,000 SYP
        'free_over_minor' => (int) env('MARKET_DELIVERY_FREE_OVER_MINOR', 50_000_000),  // 500,000 SYP
        'same_city_days' => 1,
        'other_city_days' => 3,
    ],

    // Payment methods offered at checkout (adapters in app/Modules/Payments).
    // cod always; teryaq_pay once the Teryaq Bank merchant key is set (services.teryaq_bank).
    'payment_methods' => array_values(array_filter(array_map('trim', explode(',', (string) env('MARKET_PAYMENT_METHODS', 'cod'))))),

    'orders' => [
        // A store that hasn't confirmed an order within this time loses it.
        'confirm_within_hours' => 48,
        // Delivered orders count as completed after this many days.
        'auto_complete_after_days' => 7,
    ],

    // Home page banners until promotions are managed from the dashboard
    // (Phase 6). Each points at a category.
    'home' => [
        'banners' => [
            ['id' => 'phones', 'title_ar' => 'موبايلات من عدة متاجر', 'subtitle_ar' => 'قارن الأسعار واختر الأنسب', 'category_slug' => 'phones', 'color' => '#087F5B'],
            ['id' => 'kitchen', 'title_ar' => 'كل ما يلزم مطبخك', 'subtitle_ar' => 'أدوات وأجهزة منزلية', 'category_slug' => 'home-kitchen', 'color' => '#064E3B'],
            ['id' => 'fashion', 'title_ar' => 'أزياء لكل العائلة', 'subtitle_ar' => 'رجالي، نسائي، أطفال', 'category_slug' => 'fashion', 'color' => '#10B981'],
        ],
    ],

    'uploads' => [
        'image_max_kb' => 5120,
        'document_max_kb' => 10240,
        'image_mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        'document_mimes' => ['pdf', 'jpg', 'jpeg', 'png'],
    ],
];
