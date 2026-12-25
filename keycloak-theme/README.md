# Keycloak theme

The `haven` theme for auth.havencommunity.nl. Keycloak sends some mails
itself, not through Laravel: invitations (`VestideAccountService::invite`),
"forgot password" and email verification. This theme gives them, and the
login pages people land on from them, Haven's look and informal Dutch.

- `haven/email` extends Keycloak's `base` email theme. `html/template.ftl`
  is Haven's mail layout (`resources/views/mail/layout.blade.php`) with the
  styles inlined by hand, so update it when that layout changes. The
  invitation, password reset and verification mails have their own copy.
  Every other Keycloak mail still gets the Haven frame around Keycloak's
  default text.
- `haven/login` extends `keycloak.v2` (PatternFly 5). It's mostly CSS
  (`resources/css/haven.css`) plus `messages_nl.properties`, which swaps
  Keycloak's "u" for "je" on the pages in the invite, login and reset flows.

Needs Keycloak 25 or newer (for `keycloak.v2`). Tested against 26.0 and 26.4.

## Installing (zip install)

On every idp server that runs Keycloak:

```sh
rsync -a --delete keycloak-theme/haven/ root@<idp>:/opt/keycloak/themes/haven/
# then restart Keycloak, e.g.
systemctl restart keycloak
```

Themes in `themes/` don't need `kc.sh build`, only a restart, since
Keycloak caches themes. Then, per realm, in the admin console:

1. **Realm settings → Themes**: Login theme `haven`, Email theme `haven`.
2. **Realm settings → Localization**: internationalisation on, supported
   locales `nl` and `en`, default locale `nl`. Without this every mail goes
   out in English. A user's own `locale` attribute still wins.
3. **Realm settings → General**: Display name `Haven Community`. The login
   header shows it under the logo.
4. **Realm settings → Email**: From display name `Haven Community`.

The invitation link also needs the Vestide panel as a valid redirect URI
on the login client (`KEYCLOAK_CLIENT_ID`):
`https://admin.havencommunity.nl/vestide*`. Without it Keycloak refuses
to send the mail with "Invalid redirect uri".

## Two-factor authentication

Admins (admin.havencommunity.nl and the Vestide panel) need a code from an
authenticator app. Keycloak asks for it; Laravel checks that it did, using
the `amr` claim, and refuses the admin login otherwise. Residents aren't
affected. Set Keycloak up first, then turn the Laravel check on.

In the realm:

1. **Realm roles → Create role** `require-2fa`. Give it, under **Groups →
   Role mapping**, to every group whose members log into the admin: the
   board, admin groups, Vestide. Someone logging into the admin without it
   gets a 403, since Keycloak won't ask them for a code.
2. **Authentication → Flows → browser → Duplicate** as `browser-haven`. In
   its *Conditional OTP* / *Conditional 2FA* subflow: add **Condition -
   user role** (`require-2fa`), set *Condition - user configured* to
   Disabled and *OTP Form* to Required. Someone without an app set up is
   then sent to set one up. **Action → Bind flow → Browser flow.**
3. On the *OTP Form* step (⚙): **Authentication Reference** `otp`. This is
   the value that ends up in `amr`.
4. **Clients → (`KEYCLOAK_CLIENT_ID`) → Client scopes → the dedicated
   scope → Add mapper → By configuration → Authentication Method Reference
   (AMR)**, with "Add to access token" on.

Try it with a test account in the board group while another tab stays
logged into the admin console. Then in the prod `.env`:

```
KEYCLOAK_REQUIRE_2FA=true
KEYCLOAK_SECOND_FACTOR_AMR=otp
```

A refused login is in the activity log (`auth`, `login_failed`, reason
`no_second_factor`) with the `amr` values Keycloak did send. Admins who are
already logged in stay in until their session ends. Lost phone: **Users →
(user) → Credentials**, delete the OTP; they set it up again at the next
login.

## Trying changes locally

```sh
docker run --rm -p 127.0.0.1:18181:8080 \
  -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e KC_BOOTSTRAP_ADMIN_PASSWORD=admin \
  -v "$PWD/keycloak-theme/haven:/opt/keycloak/themes/haven:ro" \
  quay.io/keycloak/keycloak:26.0 start-dev --hostname=http://127.0.0.1:18181 \
  --spi-theme-cache-themes=false --spi-theme-cache-templates=false
```

With caching off, edits show up on reload. To see mails, run Mailpit
(`axllent/mailpit`) next to it and point the realm's SMTP at port 1025.
