<?php

namespace App\Http\Controllers\Api\PublicSite;

use App\Http\Controllers\Controller;
use App\Models\PublicMenu;
use App\Models\PublicPage;
use App\Support\PublicHtml;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class PublicHtmlController extends Controller
{
    /**
     * A public page as plain HTML
     *
     * For the website's web server, which puts `head` and `body` in the
     * page it sends, so it can be read without JavaScript - see
     * docs/public-pages.md. The address the visitor asked for is in the
     * X-Page-Path header. Always a 200; empty when there is nothing to add,
     * and the website then loads as it does without this.
     */
    #[Group('Public pages')]
    public function __invoke(Request $request, string $part): Response
    {
        try {
            $html = $this->html($request, $part);
        } catch (Throwable $e) {
            // An error page would end up in the middle of the website.
            report($e);
            $html = '';
        }

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    private function html(Request $request, string $part): string
    {
        $address = (string) $request->header('X-Page-Path', '/');

        if (! preg_match('#^/([a-z0-9-]*)/?(?:\?(.*))?$#s', $address, $match)) {
            return '';
        }

        $slug = $match[1];
        parse_str($match[2] ?? '', $query);
        $chosen = in_array($query['lang'] ?? null, PublicHtml::LANGUAGES, true) ? $query['lang'] : null;

        $page = match ($slug) {
            'faq', 'privacy-policy' => null,
            '' => PublicPage::query()->published()->where('is_home', true)->first(),
            default => PublicPage::findPublished($slug),
        };

        if ($page === null && ! in_array($slug, ['faq', 'privacy-policy'], true)) {
            return '';
        }

        $language = $chosen ?? $this->language($request);
        app()->setLocale($language);

        $site = new PublicHtml($language, $chosen !== null);
        $path = $page?->path() ?? "/{$slug}";
        $title = match ($slug) {
            'faq' => __('public.faq'),
            'privacy-policy' => __('public.privacy_policy'),
            default => $site->text($page, 'title'),
        };

        return $part === 'head'
            ? view('public.html.head', [
                'title' => ($page ? $site->text($page, 'seo_title') : '') ?: $title,
                'description' => $page ? $site->text($page, 'summary') : '',
                'image' => $page?->shareImageUrl(),
                'url' => rtrim(config('services.frontend_url'), '/').$path,
                'chosen' => $chosen,
            ])->render()
            : view('public.html.body', [
                'site' => $site,
                'menu' => PublicMenu::current()->forApi(),
                'view' => $page ? 'page' : $slug,
                'page' => $page,
                'path' => $path,
                'title' => $title,
            ])->render();
    }

    /**
     * As the website itself chooses it (src/i18n.ts there), or the text
     * would change language once that takes over.
     */
    private function language(Request $request): string
    {
        $cookie = $request->cookies->get('user-locale');

        if (in_array($cookie, PublicHtml::LANGUAGES, true)) {
            return $cookie;
        }

        $browser = substr($request->getLanguages()[0] ?? '', 0, 2);

        return in_array($browser, PublicHtml::LANGUAGES, true) ? $browser : 'nl';
    }
}
