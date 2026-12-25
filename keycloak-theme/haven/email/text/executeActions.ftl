<#ftl output_format="plainText">
<#assign invite = requiredActions?? && requiredActions?seq_contains("UPDATE_PASSWORD") && requiredActions?seq_contains("VERIFY_EMAIL")>
<#if user?? && (user.firstName)?has_content>${msg("havenGreetingName", user.firstName)}<#else>${msg("havenGreeting")}</#if>

<#if invite>
${msg("havenInviteBody")}
<#else>
${msg("havenExecuteActionsBody")}
<#if requiredActions??><#list requiredActions as action>
- ${msg("requiredAction.${action}")}
</#list></#if>
</#if>

${link}

${msg("havenLinkExpiry", linkExpirationFormatter(linkExpiration))} ${msg("havenExecuteActionsIgnore")}

Haven Community
