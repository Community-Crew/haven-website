<#import "template.ftl" as layout>
<#-- UPDATE_PASSWORD + VERIFY_EMAIL together is a new account being set up
     (VestideAccountService::invite); anything else is an admin asking an
     existing user to do something. -->
<#assign invite = requiredActions?? && requiredActions?seq_contains("UPDATE_PASSWORD") && requiredActions?seq_contains("VERIFY_EMAIL")>
<@layout.emailLayout>
<@layout.greeting/>
<#if invite>
<@layout.paragraph>${msg("havenInviteBody")}</@layout.paragraph>
<@layout.button href=link label=msg("havenInviteButton")/>
<#else>
<@layout.paragraph>${msg("havenExecuteActionsBody")}</@layout.paragraph>
<#if requiredActions??>
<ul style="margin:0 0 1rem 0;padding-left:1.25rem;color:#1f2937">
<#list requiredActions as action><li>${msg("requiredAction.${action}")}</li></#list>
</ul>
</#if>
<@layout.button href=link label=msg("havenExecuteActionsButton")/>
</#if>
<@layout.footnote expiry=linkExpirationFormatter(linkExpiration) ignore=msg("havenExecuteActionsIgnore")/>
</@layout.emailLayout>
