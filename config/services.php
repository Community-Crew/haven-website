<?php

return [
    'admin_domain' => env('ADMIN_DOMAIN', 'admin.havencommunity.test'),

    'frontend_url' => env('FRONTEND_URL', 'https://havencommunity.nl'),

    // Bare host for domain-based route matching (Route::domain()) and the
    // same thing with a scheme for building actual links - see QrCode.
    'qr_domain' => env('QR_DOMAIN', 'qr.havencommunity.test'),
    'qr_app_url' => env('QR_APP_URL', 'https://qr.havencommunity.test'),

    'keycloak' => [
        'client_id' => env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
        'redirect' => env('ADMIN_APP_URL').'/oauth/keycloak/callback',
        'base_url' => env('KEYCLOAK_BASE_URL'),   // Specify your keycloak server URL here
        'realms' => env('KEYCLOAK_REALM'),         // Specify your keycloak realm
        'admin_client_id' => env('KEYCLOAK_ADMIN_CLIENT_ID'),
        'admin_client_secret' => env('KEYCLOAK_ADMIN_CLIENT_SECRET'),
        // Refuse admin logins without a second factor. Off until Keycloak
        // sends the "amr" claim (see keycloak-theme/README.md), or nobody
        // gets in.
        'require_2fa' => (bool) env('KEYCLOAK_REQUIRE_2FA', false),
        // "amr" values that count as a second factor: the references set on
        // the OTP Form (and WebAuthn, if used) executions in Keycloak.
        'second_factor_amr' => array_filter(array_map('trim', explode(',', env('KEYCLOAK_SECOND_FACTOR_AMR', 'otp')))),
    ],

    /*
     * WhatsApp Cloud API, for verifying phone numbers: the resident sends a
     * code to Haven's number (see PhoneVerificationService). Without
     * WHATSAPP_NUMBER and WHATSAPP_APP_SECRET the feature is off.
     */
    'whatsapp' => [
        // Haven's WhatsApp number, digits only with country code (31612345678).
        'number' => env('WHATSAPP_NUMBER'),
        // Meta app secret, to check the webhook's X-Hub-Signature-256.
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        // Chosen by us, entered in Meta's webhook settings.
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        // For the confirmation reply. Optional: verification works without.
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v23.0'),
    ],

    /*
     * Discord: residents and members link their account in the app (OAuth),
     * and the Haven bot adds them to the server with the role(s) they
     * qualify for; app:sync-discord-roles keeps them up to date. Off until
     * the client, bot token and server id are set. See DiscordService.
     */
    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'bot_token' => env('DISCORD_BOT_TOKEN'),
        'guild_id' => env('DISCORD_GUILD_ID'),
        // Role ids (Developer Mode → right-click the role → Copy Role ID).
        // The bot's own role must sit above these in the role list.
        'resident_role_id' => env('DISCORD_RESIDENT_ROLE_ID'),
        'member_role_id' => env('DISCORD_MEMBER_ROLE_ID'),
    ],
];
