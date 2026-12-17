<?php

/*
 * Commission shared drives in Google Workspace. Off until configured: a
 * service account with domain-wide delegation, acting as a Workspace
 * admin. Each commission position that has a drive role gets its own
 * Google group, and that group is given the role on the commission's
 * shared drive - so who has access follows who holds the position.
 */
return [
    // JSON key of the service account.
    'service_account' => env('GOOGLE_WORKSPACE_SERVICE_ACCOUNT', storage_path('app/private/google-workspace.json')),
    // The Workspace admin the service account acts as. It becomes the
    // organiser of drives created from the admin panel.
    'admin' => env('GOOGLE_WORKSPACE_ADMIN'),
    // Groups are made as <prefix><commission>-<position>@<domain>, e.g.
    // drive-tuincommissie-voorzitter@havencommunity.nl.
    'group_domain' => env('GOOGLE_WORKSPACE_GROUP_DOMAIN', 'havencommunity.nl'),
    'group_prefix' => env('GOOGLE_WORKSPACE_GROUP_PREFIX', 'drive-'),

    // Workspace accounts for everyone holding a commission position, so
    // they open the drive with an account of ours rather than a personal
    // address. Haven only makes the identity; licences follow the org unit
    // in Workspace. They sign in through Haven (Keycloak SAML): the
    // account's address is written to the Keycloak user as an attribute
    // for the NameID mapper.
    'accounts' => [
        'enabled' => (bool) env('GOOGLE_WORKSPACE_CREATE_ACCOUNTS', false),
        'domain' => env('GOOGLE_WORKSPACE_USER_DOMAIN', 'bewoner.havencommunity.nl'),
        'org_unit' => env('GOOGLE_WORKSPACE_ORG_UNIT', '/Commissies'),
        // Where suspended accounts go (e.g. an org unit without licences);
        // empty leaves them where they are.
        'suspended_org_unit' => env('GOOGLE_WORKSPACE_SUSPENDED_ORG_UNIT'),
        'keycloak_attribute' => env('GOOGLE_WORKSPACE_KEYCLOAK_ATTRIBUTE', 'google_email'),
    ],
];
