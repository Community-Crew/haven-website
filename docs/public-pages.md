# Public pages

Admins make the public website's pages in Filament (Content → Public pages)
and its menus (Content → Website menus). The frontend shows them; nothing has
to be deployed for a new page.

## Adding a kind of block

1. `App\Support\PublicPageBlocks::block()`: what the API sends.
2. `PublicPageForm::blocks()`: its editor. Name image fields `image` or
   `images`, or the daily media cleanup won't see they're in use.
3. Frontend: a type in `src/types/publicPage.ts`, and a component listed in
   `src/components/pages/PageBlocks.vue`. Older versions of the app skip it.

New top-level routes in the frontend also go in `PublicPage::RESERVED_SLUGS`.

## Web server

The website is a JavaScript app, and link previews (WhatsApp, Discord, ...)
don't run JavaScript. The frontend's nginx has to send those visitors, and
the sitemap, to the API. **This isn't part of either deploy; set it up once
on the server.**

This config hasn't been run yet: check it with `nginx -t` and the command below.

    # In the http block:
    map $http_user_agent $is_link_preview {
        default 0;
        "~*(WhatsApp|Discordbot|Slackbot|TelegramBot|Twitterbot|facebookexternalhit|LinkedInBot|Signal)" 1;
    }

    # In the frontend's server block; API_HOST is the API's host name:
    location = /sitemap.xml {
        proxy_pass https://API_HOST/api/v1/sitemap.xml;
        proxy_ssl_server_name on;
    }

    location ~ "^/([a-z0-9-]*)$" {
        if ($is_link_preview) {
            rewrite ^/(.*)$ /_share/$1 last;
        }
        try_files $uri /index.html;
    }

    location /_share/ {
        internal;
        proxy_pass https://API_HOST/api/v1/share/;
        proxy_ssl_server_name on;
    }

Check it with:

    curl -A WhatsApp https://havencommunity.nl/about-us | grep og:title

A page the API doesn't know, like /privacy-policy, gives link previews a 404.
Visitors with a browser never notice.
