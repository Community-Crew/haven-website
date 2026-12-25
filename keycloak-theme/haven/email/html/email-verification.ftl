<#import "template.ftl" as layout>
<@layout.emailLayout>
<@layout.greeting/>
<@layout.paragraph>${msg("havenEmailVerificationBody")}</@layout.paragraph>
<@layout.button href=link label=msg("havenEmailVerificationButton")/>
<@layout.footnote expiry=linkExpirationFormatter(linkExpiration) ignore=msg("havenEmailVerificationIgnore")/>
</@layout.emailLayout>
