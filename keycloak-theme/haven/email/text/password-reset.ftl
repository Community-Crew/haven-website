<#ftl output_format="plainText">
<#if user?? && (user.firstName)?has_content>${msg("havenGreetingName", user.firstName)}<#else>${msg("havenGreeting")}</#if>

${msg("havenPasswordResetBody")}

${link}

${msg("havenLinkExpiry", linkExpirationFormatter(linkExpiration))} ${msg("havenPasswordResetIgnore")}

Haven Community
