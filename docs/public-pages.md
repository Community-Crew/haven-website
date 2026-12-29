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
4. `resources/views/public/html/page.blade.php`: the same without JavaScript.

New top-level routes in the frontend also go in `PublicPage::RESERVED_SLUGS`.

## Web server

The website is a JavaScript app. For visitors without JavaScript, search
engines and link previews (WhatsApp, Discord, ...), the API makes the same
pages as plain HTML: `GET /api/v1/html/head` and `/html/body`. The frontend's
nginx puts those in `index.html` with server-side includes (SSI); the
includes are already in that file. With JavaScript, the app replaces the
plain page once it has loaded its own.

**The nginx part isn't in either deploy; set it up once on the server**, after
both have been deployed. Until then, and when the API is down, the website
works as before, with JavaScript only.

    # In the frontend's server block; API_HOST is the API's host name:
    location = /index.html {
        ssi on;
    }

    location /_html/ {
        internal;
        proxy_pass https://API_HOST/api/v1/html/;
        proxy_ssl_server_name on;
        # The address the visitor asked for.
        proxy_set_header X-Page-Path $request_uri;
        # nginx can't insert a compressed answer.
        proxy_set_header Accept-Encoding "";
        # Rather no text than a slow website.
        proxy_connect_timeout 2s;
        proxy_read_timeout 3s;
        # Nor an error page in the middle of it.
        proxy_intercept_errors on;
        error_page 400 403 404 429 500 502 503 504 =200 /_html_empty;
    }

    location = /_html_empty {
        internal;
        return 200 "";
    }

    location = /sitemap.xml {
        proxy_pass https://API_HOST/api/v1/sitemap.xml;
        proxy_ssl_server_name on;
    }

The existing `try_files ... /index.html` stays as it is.

Tested with nginx 1.24. On the server, check it with `nginx -t`, and then with

    curl https://havencommunity.nl/contact | grep -E '<title>|<h1>'

The language is the one in `?lang=nl` or `?lang=en`, else the visitor's earlier
choice, else that of their browser, else Dutch.

`GET /api/v1/share/{slug}` is a bare page for link previews only, for a server
without SSI.
