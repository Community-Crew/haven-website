# Digital member card

Status (2026-12-04): the in-app card, the in-app and admin scanners and the
Google Wallet backend are built. Google Wallet needs an issuer account before it works.
Apple Wallet is not built.

## How it works

Every membership gets a **member number** the first time it becomes active
(`memberships.member_number`, given out in `MembershipObserver::saved`,
never reused). Existing active and suspended members were numbered by
`joined_at` in the migration.

The card's QR code is

```
HAVEN1:<member number>:<8-digit code>
```

The code is a **TOTP** (RFC 6238, HMAC-SHA1, 30 s steps) from a secret per
membership (`memberships.card_secret`, encrypted, kept out of the audit log).
This is the same scheme Google Wallet uses for rotating barcodes, so the app
and a wallet pass show codes that one scanner checks.

- **App** (`/dashboard/member-card`): fetches `GET /api/v1/user/member-card`,
  which includes the secret, and computes the code on the phone. The card
  works offline: it is kept in Capacitor Preferences and cleared on logout.
  A moving sheen and a running clock make a screenshot easy to spot, and the
  code is dead within a minute or two anyway.
- **Checking**: admin page **Members → Check member card**, or
  `POST /api/v1/member-card/check` for a future in-app scanner. Both need the
  Shield permission `View:CheckMemberCard`; give it to Bestuur and to any
  volunteers. Results are *valid*, *expired* (old code or screenshot),
  *inactive* (suspended or ended) or *invalid*. A code scanned twice in its
  lifetime shows as "valid - scanned before". The scanner sees name, number,
  type and voting rights only.
- **Scanning in the app** (`/dashboard/member-card/scan`, shown to people
  whose profile has `can_check_member_cards`): uses the camera in the page,
  reading QR codes with the browser's `BarcodeDetector` where there is one
  and jsQR otherwise. It works on iPhone, on Android and in the browser,
  without a native plugin. Valid cards clear after 3 s; anything else stays
  until tapped.
- **Scanning in the admin**: also uses `BarcodeDetector`, so the camera only
  works in Chrome on Android or desktop. Elsewhere there's a text field that a
  handheld USB/Bluetooth scanner can type into.
- **Lost phone**: "Reset card" (`POST /api/v1/user/member-card/reset`) issues
  a new secret, so codes from the old phone or wallet pass stop working.

## Google Wallet (rotating barcode: supported)

Google Wallet supports rotating TOTP barcodes on **Generic** passes, and lists
membership cards as a use case for that pass type. See
<https://developers.google.com/wallet/generic/resources/rotating-barcodes>.

`GoogleWalletService` is built and tested against a faked API:

- "Add to Google Wallet" first writes the class and object over the REST API
  (insert, or update on 409), then returns a save link whose JWT only names
  the object, so the secret never appears in the link (Google's own advice).
- The pass has `rotatingBarcode` with `valuePattern`
  `HAVEN1:<n>:{totp_value_0}`, `TOTP_SHA1`, a 30 s period, 8 digits, and the
  membership's secret as hex.
- When the membership's status changes, or the card is reset, the
  `SyncGoogleWalletPass` job pushes the change (state `EXPIRED` once it's no
  longer active). This only runs for memberships that have added the pass.

To turn it on:

1. Create an issuer account in the Google Pay & Wallet Console and request
   publishing access. Google reviews it.
2. Create a Google Cloud service account and enable the Google Wallet API.
   Add the service account as a user on the issuer account and download its
   JSON key.
3. Set in `.env`: `GOOGLE_WALLET_ISSUER_ID`, `GOOGLE_WALLET_SERVICE_ACCOUNT`
   (path to the JSON key, default `storage/app/private/google-wallet.json`),
   `WALLET_LOGO_URL` (public HTTPS PNG), optionally
   `WALLET_BACKGROUND_COLOR`, and `GOOGLE_WALLET_ORIGINS` (defaults to
   `FRONTEND_URL`).
4. The app shows the button as soon as `wallets.google` is true.

Still unchecked: whether rotating barcodes need extra approval for the
issuer account (the docs page doesn't mention any), and how a pass shows its
rotating barcode while the phone is offline. Test with a real pass first.

## Apple Wallet (not built)

The Apple developer pages could not be read with the tools available
(rendered by JavaScript), so this is based on prior knowledge and still needs
checking against Apple's documentation:

- A pass's barcode is part of `pass.json`. It **can change**, but only by
  issuing an updated pass: Apple's "update passes" web service plus an APNs
  push, after which the phone downloads the new version. There is **no
  built-in rotating/TOTP barcode** like Google's.
- Updates every 30 s aren't what this mechanism is for, and the phone fetches
  them when it chooses. So an Apple pass would carry a mostly fixed barcode.
  It would be refreshed when the membership or secret changes, and possibly
  on a slow schedule (e.g. daily).
- Options: (a) Apple pass with a fixed code that the scanner accepts as
  "valid, static pass" (weaker, fine for discounts, not for ALV votes);
  (b) no Apple pass, and iPhone users use the in-app card (it works offline).
- Needs: Pass Type ID and certificate from the Apple Developer account, the
  Apple WWDR certificate, signing `.pkpass` files (e.g. `pkpass/pkpass`), and
  the update web service (`/v1/devices/...`, `/v1/passes/...`). Config keys
  are already in `config/wallet.php` (`APPLE_WALLET_*`).

Recommendation: start with option (b). Revisit if iPhone users ask for a
Wallet pass.

## Next

- Optional: accept a tag/key scan at the same scanner (`access_tag_hash`).

## Open questions for the board

1. What is the card used for (ALV, bar, partners)? This decides whether an
   Apple pass with a fixed code is good enough.
2. Who may scan: board only, or also volunteers?
3. Member numbers now start at 1. Should they continue from an existing
   paper or Excel administration instead? If so, renumber before go-live.
