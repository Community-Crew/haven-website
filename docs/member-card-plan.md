# Digital member card - plan

Status: proposal, nothing built yet. Written 2026-12-04, alongside the
board's Verify members page (`/users/verify`).

## What it's for

A member shows something that proves "I'm a current Haven member, of this
type". Likely moments (to confirm with the board):

- entry and voting at the ALV (voting rights differ per member type),
- member prices or member-only events (bar, activities),
- discounts at partners, if any.

Each of these needs a check that a board member or volunteer can do in a few
seconds, on their own phone, and that still works when the membership has
ended or been suspended.

## What we already have

- `Membership` with status, `MemberType` (voting rights, beneficiary,
  honorary), `joined_at`, and since #125 an in-person ID check
  (`identity_verified_at/by`).
- `access_tag_hash`: physical tags/keys, hashed with the app key. The
  Verify members page can link one when the board approves someone.
- `endroid/qr-code` and the `qr.havencommunity.nl` domain.
- The app (Vue + Capacitor) already has `MembershipCard.vue` on the profile,
  which shows the status but is not a card you can show.

## Proposal

### Phase 1 - card in the app, with a QR code that changes

A "Member card" screen in the app (and the web dashboard):

- name, member type, member since, member number, Haven logo, a "valid" mark;
- a QR code holding a **signed token** that is valid for ~60 seconds and
  refreshes on screen. A screenshot is useless a minute later, so cards
  can't be passed around.

The token is `member number + expiry`, signed with an **Ed25519** key on the
server (`sodium_crypto_sign`, built into PHP). No name or birth date in the
QR code itself.

Checking: a **"Check member card"** page for people with a new
`Scan:MemberCard` permission (board, bar volunteers). It opens the camera,
scans the code, and shows a big green/red result with the name, the member
type and whether they can vote. The check calls the API, so an ended or
suspended membership shows red straight away. Because the signature is
Ed25519, an offline check (valid signature, not expired) is possible later
if wifi at an event is a problem.

What this needs:

- `memberships.member_number` (sequential, given out on approval, never
  reused), shown on the card and in the admin;
- `GET /api/v1/user/member-card`: card data plus a fresh token, only for
  `ACTIVE` memberships;
- `POST /api/v1/member-card/check` (scanner role): checks the token and
  returns name, type, voting rights and status;
- the card screen in the frontend and a scanner screen. The scanner can be
  in the app (`@capacitor-mlkit/barcode-scanning`) or a web page using the
  `BarcodeDetector` API / a small JS library.

About 1-2 days for backend and frontend together.

### Phase 2 - Apple Wallet / Google Wallet (optional)

Nice to have: the card works with the app closed, on the lock screen.
Trade-offs:

- **Apple Wallet** (`.pkpass`): needs a Pass Type ID and signing certificate
  from the Apple Developer account (the iOS app probably already has one), and
  a small web service so passes update or void when a membership ends.
  PHP: `pkpass/pkpass`.
- **Google Wallet**: a free issuer account; a "Save to Google Wallet" link is
  a signed JWT, with updates over the Wallet API.
- **Limitation:** wallet barcodes are fixed. They would hold the member
  number, and checking still goes through the scanner page, which looks up
  the live status. That makes them weaker against sharing than the in-app
  code, which is fine for discounts but not for ALV voting.

Recommendation: build phase 1 first, and add wallet passes only if members
ask for them.

### Physical cards

Not recommended as a separate thing: the tags/keys from Vestide already
serve that purpose. The scanner page could later accept a tag scan (NFC/USB
reader) and look it up through `access_tag_hash`.

## Privacy

- The QR code carries only a member number, an expiry and a signature.
- The scanner sees name, type and voting rights, never birth date, phone or
  address.
- Scans are not logged by default. If ALV attendance needs a register, it
  gets its own explicit "check in for this ALV" action.
- A card stops working when the membership is no longer `ACTIVE`, and so
  also on move-out or anonymization.

## Open questions for the board

1. What is the card actually used for (ALV, bar, partners)? This decides
   whether phase 2 is worth it.
2. Who may scan: board only, or also volunteers?
3. Does the existing Apple Developer account allow us to add a Pass Type ID?
4. Member numbers: start at 1, or continue from an existing paper or Excel
   administration?
