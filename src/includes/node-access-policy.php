<?php

/** Shared Apache 2.4 rules for distribution roots and fresh runtime policies. */
function cmsNodeAccessPolicyApacheRules(): string
{
    return <<<'APACHE'
# Apache 2.4 authz_core and mod_rewrite are required; missing modules fail closed.
Options -Indexes -MultiViews
<FilesMatch "(?i)^(?:\..*|.*\.config\.(?:json|toon)(?:\..*)?|poff\.node\.json(?:\..*)?|auth\.config\.php(?:\..*)?|edit\.(?:not-)?allow|.*(?:\.(?:bak|backup|old|orig|save|tmp|temp|swp|swo)(?:\..*)?|~))$">
    Require all denied
</FilesMatch>
RewriteEngine On
RewriteRule (^|/)\.works(?:/|$) - [F,L,NC]
# Other private dot paths stay private; public .layout assets remain reachable.
RewriteRule (^|/)\.(?!layout(?:/|$)) - [F,L,NC]
RewriteRule ^(?!index\.php$).+\.(?:php[0-9]?|phtml|phar)(?:/|$) - [F,L,NC]
# Also deny alternate handlers, source suffixes and disguised executable names.
RewriteRule ^(?!index\.php$).+\.(?:php[0-9]?|phtml|phar|phps|cgi|pl|fcgi|fpl)(?:[./]|$) - [F,L,NC]
APACHE;
}
