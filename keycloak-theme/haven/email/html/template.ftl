<#--
  Haven's mail layout (resources/views/mail/layout.blade.php), with the
  compiled Tailwind classes written out as inline styles by hand - Keycloak
  has no inlining step, and mail clients ignore <style> blocks. Keep the two
  in step when the Haven layout changes.

  Every Keycloak mail goes through emailLayout, so mails without their own
  template here (event notifications, org invites, ...) still get the Haven
  frame around Keycloak's default text.

  Every table and cell spells out border-collapse and padding: some clients
  collapse table borders by default (which drops border-radius and draws a
  square box) or pad cells (a white line between the header and the wave).
-->
<#macro emailLayout>
<!DOCTYPE html>
<html lang="${(locale.language)!'nl'}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:0;background-color:#f3e7d5;font-family:ui-sans-serif,system-ui,sans-serif;color:#000">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f3e7d5;padding-top:2rem;padding-bottom:2rem">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;border-collapse:separate;border-spacing:0;background-color:#fff;overflow:hidden;box-shadow:4px 4px 0px 0px #091d4b;border-radius:1rem;border:2px solid #091d4b">
                    <tr>
                        <td style="background-color:#091d4b;padding:1.5rem 2rem 0 2rem;font-size:1.25rem;line-height:1.75rem;font-weight:700;color:#ffbf38">
                            Haven Community
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#fff;padding:0;font-size:0;line-height:0;vertical-align:top">
                            <svg viewBox="0 0 1440 110" width="100%" height="44" preserveAspectRatio="none" style="display:block">
                                <path style="fill:#091d4b" d="M1440,55L1416,51.3C1392,48,1344,40,1296,36.7C1248,33,1200,33,1152,31.2C1104,29,1056,26,1008,38.5C960,51,912,81,864,91.7C816,103,768,95,720,91.7C672,88,624,88,576,89.8C528,92,480,95,432,82.5C384,70,336,40,288,38.5C240,37,192,62,144,73.3C96,84,48,81,0,71.5L0,0L1440,0Z" />
                            </svg>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:2rem;font-size:15px;line-height:1.625">
                            <#nested>
                        </td>
                    </tr>
                </table>
                <p style="font-size:.75rem;line-height:1rem;color:#6b7280;margin-top:1rem">Haven Community</p>
            </td>
        </tr>
    </table>
</body>
</html>
</#macro>

<#macro greeting>
<p style="margin:0 0 1rem 0"><#if user?? && (user.firstName)?has_content>${msg("havenGreetingName", user.firstName)}<#else>${msg("havenGreeting")}</#if></p>
</#macro>

<#macro paragraph>
<p style="margin:0 0 1rem 0;color:#1f2937"><#nested></p>
</#macro>

<#-- The app's primary button (bg-haven-blue, border-2, rounded-xl), as a
     table so Outlook keeps the padding. -->
<#macro button href label>
<table role="presentation" cellpadding="0" cellspacing="0" style="margin:1.5rem 0;border-collapse:separate;border-spacing:0">
    <tr>
        <td style="padding:0;background-color:#091d4b;border:2px solid #091d4b;border-radius:.75rem;box-shadow:3px 3px 0px 0px #000">
            <a href="${href}" style="display:inline-block;padding:.75rem 1.5rem;color:#fff;font-size:.8rem;font-weight:900;text-transform:uppercase;letter-spacing:.1em;text-decoration:none">${label}</a>
        </td>
    </tr>
</table>
</#macro>

<#-- No pasted-out link under the button: action tokens are ~900 characters
     and would fill half the mail. The text/plain part carries the link. -->
<#macro footnote expiry ignore>
<p style="margin:0;font-size:.875rem;line-height:1.25rem;color:#4b5563">${msg("havenLinkExpiry", expiry)} ${ignore}</p>
</#macro>
