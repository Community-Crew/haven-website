<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Support\AdminLocale;
use App\Filament\Support\AdminUi;
use App\Filament\Support\HavenColors;
use App\Filament\Support\Workspaces;
use App\Filament\Widgets\MembershipsOverview;
use App\Filament\Widgets\OverRegistrationOverview;
use App\Filament\Widgets\PendingActionsOverview;
use App\Filament\Widgets\SentMailOverview;
use App\Filament\Widgets\UpcomingReservations;
use App\Http\Controllers\Admin\ToggleAdminLocaleController;
use App\Http\Controllers\Admin\ToggleAdminUiController;
use App\Http\Controllers\Auth\KeycloakAdminController;
use App\Http\Middleware\AuthenticateAdminWithKeycloak;
use App\Http\Middleware\UseAdminLocale;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentColor;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->domain(config('services.admin_domain'))
            ->path('')
            ->colors([
                'primary' => Color::Blue,
            ])
            // The compact look (AdminUi, toggled per admin from the user
            // menu). These closures run at render time, after the admin is
            // known; its colours and table defaults are set in boot() below.
            ->sidebarCollapsibleOnDesktop(fn (): bool => AdminUi::isCompact())
            ->sidebarWidth(fn (): string => AdminUi::isCompact() ? '17rem' : '20rem')
            ->maxContentWidth(fn (): ?Width => AdminUi::isCompact() ? Width::SevenExtraLarge : null)
            // Workspaces instead of a sidebar entry per table; returning
            // true keeps Filament's own navigation for the classic look.
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder|bool => AdminUi::isCompact()
                ? Workspaces::navigation($builder)
                : true)
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn (): ?View => AdminUi::isCompact()
                    ? view('filament.compact.workspace-tabs', ['workspace' => Workspaces::current()])
                    : null,
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): ?HtmlString => AdminUi::isCompact()
                    ? new HtmlString('<link rel="stylesheet" href="'.e(AdminUi::stylesheetUrl()).'" />')
                    : null,
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                PendingActionsOverview::class,
                OverRegistrationOverview::class,
                MembershipsOverview::class,
                SentMailOverview::class,
                UpcomingReservations::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([
                UseAdminLocale::class,
            ], isPersistent: true)
            ->authMiddleware([
                AuthenticateAdminWithKeycloak::class,
            ])
            ->strictAuthorization()
            // Filament defaults every relation manager on a resource's View
            // page to read-only, hiding Create/Edit/Delete regardless of the
            // viewer's actual permissions. This app manages nested data
            // (memberships, board positions, reservation checks/notes, ...)
            // from exactly those View pages - there's no separate page for
            // them - so the per-model policies already in place should be
            // the only thing gating those actions.
            ->readOnlyRelationManagersOnResourceViewPagesByDefault(false)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->routes(function () {
                Route::get('/oauth/keycloak/redirect', [KeycloakAdminController::class, 'redirect'])
                    ->name('oauth.keycloak.redirect');

                Route::get('/oauth/keycloak/callback', [KeycloakAdminController::class, 'callback'])
                    ->name('oauth.keycloak.callback');
            })
            ->authenticatedRoutes(function () {
                Route::post('/ui-layout', ToggleAdminUiController::class)
                    ->name('ui-layout.toggle');
                Route::post('/language', ToggleAdminLocaleController::class)
                    ->name('language.toggle');
            })
            ->plugins([
                FilamentShieldPlugin::make(),
            ])
            // Super admins can open the Vestide panel too (see
            // User::canAccessPanel()) - this is the way there and back.
            ->userMenuItems([
                Action::make('toggleAdminUi')
                    ->label(fn (): string => AdminUi::isCompact() ? 'Switch to classic layout' : 'Switch to compact layout')
                    ->icon(fn (): string => AdminUi::isCompact() ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-squares-2x2')
                    ->url(fn (): string => route('filament.admin.ui-layout.toggle'))
                    ->postToUrl(),
                // Named in the language it switches to, so it's findable
                // by someone who doesn't read the current one.
                Action::make('toggleAdminLocale')
                    ->label(fn (): string => AdminLocale::for(auth()->user()) === 'nl' ? 'Switch to English' : 'Naar Nederlands')
                    ->icon('heroicon-o-language')
                    ->url(fn (): string => route('filament.admin.language.toggle'))
                    ->postToUrl(),
                Action::make('vestidePanel')
                    ->label('Vestide dashboard')
                    ->icon('heroicon-o-arrows-right-left')
                    ->url(fn () => Filament::getPanel('vestide')->getUrl())
                    ->visible(fn () => (bool) auth()->user()?->isSuperAdmin()),
            ])
            // Daily-use groups (Members, Bookings, Agenda) are left expanded;
            // everything touched less often defaults collapsed so the
            // sidebar opens onto what admins actually need day to day
            // instead of a full wall of options.
            ->navigationGroups([
                'Members',
                'Bookings',
                'Agenda',
                NavigationGroup::make('Board & Commissions')->collapsed(),
                NavigationGroup::make('Facilities')->collapsed(),
                NavigationGroup::make('Property')->collapsed(),
                NavigationGroup::make('Content')->collapsed(),
                NavigationGroup::make('Communication')->collapsed(),
                NavigationGroup::make('System')->collapsed(),
                NavigationGroup::make(__('filament-shield::filament-shield.nav.group'))->collapsed(),
            ]);
    }

    public function boot(): void
    {
        // Only linked for admins on the compact layout (the HEAD_END hook).
        FilamentAsset::register([
            Css::make('admin-compact', AdminUi::stylesheetPath())->loadedOnRequest(),
            // The pass scanner's QR reader where the browser has none (iPhone).
            Js::make('jsqr', resource_path('js/vendor/jsQR.js'))->loadedOnRequest(),
        ]);

        // Panel colours get registered before the session has started, so
        // the admin's choice isn't known yet; the serving event runs after.
        Filament::serving(function (): void {
            if (AdminUi::isCompact()) {
                FilamentColor::register(HavenColors::palettes());
            }
        });

        // Denser tables to go with it: more rows per page (the first option
        // is the default), striped so a row is easy to follow across. A
        // table that sets its own pagination still wins.
        Table::configureUsing(function (Table $table): void {
            if (! AdminUi::isCompact()) {
                return;
            }

            $table
                ->striped()
                ->paginationPageOptions([25, 50, 100]);
        });
    }
}
