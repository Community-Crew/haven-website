<#import "template.ftl" as layout>
<@layout.emailLayout>
<@layout.greeting/>
<@layout.paragraph>${msg("havenPasswordResetBody")}</@layout.paragraph>
<@layout.button href=link label=msg("havenPasswordResetButton")/>
<@layout.footnote expiry=linkExpirationFormatter(linkExpiration) ignore=msg("havenPasswordResetIgnore")/>
</@layout.emailLayout>
