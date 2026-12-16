<?php

/*
 * Member cards in Apple and Google Wallet. Both stay off until configured;
 * the in-app card works without either. See docs/member-card-plan.md.
 */
return [
    // Public HTTPS images shown on passes (Google fetches them itself).
    'logo_url' => env('WALLET_LOGO_URL'),
    // Members and residents differ in colour, so the door can tell at a glance.
    // `?:` rather than a default: an unquoted `#091d4b` in .env is a comment,
    // which leaves the variable empty instead of unset.
    'background_color' => env('WALLET_BACKGROUND_COLOR') ?: '#091d4b',
    'resident_background_color' => env('WALLET_RESIDENT_BACKGROUND_COLOR') ?: '#ffbf38',

    'google' => [
        // Google Pay & Wallet Console > Google Wallet API > Issuer ID.
        'issuer_id' => env('GOOGLE_WALLET_ISSUER_ID'),
        // JSON key of a service account added as a user on the issuer account.
        'service_account' => env('GOOGLE_WALLET_SERVICE_ACCOUNT', storage_path('app/private/google-wallet.json')),
        'class_suffix' => env('GOOGLE_WALLET_CLASS_SUFFIX', 'haven-member'),
        // Pages allowed to show the "Add to Google Wallet" button.
        'origins' => array_filter(explode(',', (string) env('GOOGLE_WALLET_ORIGINS', env('FRONTEND_URL', '')))),
    ],

    // Not built yet: needs a Pass Type ID and certificate from the Apple
    // Developer account.
    'apple' => [
        'pass_type_id' => env('APPLE_WALLET_PASS_TYPE_ID'),
        'team_id' => env('APPLE_WALLET_TEAM_ID'),
        'certificate' => env('APPLE_WALLET_CERTIFICATE', storage_path('app/private/apple-wallet.p12')),
        'certificate_password' => env('APPLE_WALLET_CERTIFICATE_PASSWORD'),
    ],
];
