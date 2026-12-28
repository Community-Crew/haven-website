<?php

namespace App\Filament\Support;

use App\Filament\Pages\CheckMemberCard;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DefaultRoomRules;
use App\Filament\Pages\ImportVestideMutaties;
use App\Filament\Pages\PrivacyPolicy;
use App\Filament\Pages\PublicMenus;
use App\Filament\Pages\ReservationHeatmap;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\AgendaExports\AgendaExportResource;
use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Resources\Agendas\AgendaResource;
use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\BoardPositionAssignments\BoardPositionAssignmentResource;
use App\Filament\Resources\BoardPositions\BoardPositionResource;
use App\Filament\Resources\BoardPositionSignatures\BoardPositionSignatureResource;
use App\Filament\Resources\Commissions\CommissionResource;
use App\Filament\Resources\FaqCategories\FaqCategoryResource;
use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Filament\Resources\Media\MediaResource;
use App\Filament\Resources\MemberTypes\MemberTypeResource;
use App\Filament\Resources\PublicPages\PublicPageResource;
use App\Filament\Resources\QrCodes\QrCodeResource;
use App\Filament\Resources\QuestionTemplates\QuestionTemplateResource;
use App\Filament\Resources\ReservationChecks\ReservationCheckResource;
use App\Filament\Resources\ReservationPolicies\ReservationPolicyResource;
use App\Filament\Resources\Reservations\Pages\ReservationAgenda;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Rooms\RoomResource;
use App\Filament\Resources\SentEmails\SentEmailResource;
use App\Filament\Resources\Sublets\SubletResource;
use App\Filament\Resources\Units\UnitResource;
use App\Filament\Resources\Users\Pages\PhoneNumbers;
use App\Filament\Resources\Users\Pages\VerifyMembers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Membership;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Closure;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;

/**
 * The compact layout's structure: instead of a sidebar entry per table,
 * a handful of workspaces built around what an admin is doing (people,
 * rooms, activities, ...), each with its own tabs along the top of the
 * page. URLs stay exactly the same as in the classic layout - this only
 * changes how the pages are grouped and reached.
 */
final class Workspaces
{
    /**
     * @return list<array{key: string, label: string, icon: string, badge: ?Closure, tabs: list<array{label: string, url: Closure, visible: Closure, routes: list<string>, badge: ?Closure}>}>
     */
    public static function all(): array
    {
        $applications = fn (): ?string => self::count(Membership::readyForReviewCount());
        $sharedPhones = fn (): ?string => self::count(User::query()->withSharedPhone()->whereNull('anonymized_at')->count());

        return [
            self::workspace('today', 'Today', 'heroicon-o-home', [
                self::tab('Overview', fn () => Dashboard::getUrl(), fn () => true, ['pages.dashboard']),
            ]),

            self::workspace('people', 'People', 'heroicon-o-users', [
                self::tab('Members & users', fn () => UserResource::getUrl('index'), fn () => UserResource::canViewAny(), ['resources.users.index', 'resources.users.view', 'resources.users.edit', 'resources.memberships.*']),
                self::tab('Verify', fn () => UserResource::getUrl('verify'), fn () => VerifyMembers::canAccess(), ['resources.users.verify'], $applications),
                self::tab('Phone numbers', fn () => UserResource::getUrl('phones'), fn () => PhoneNumbers::canAccess(), ['resources.users.phones'], $sharedPhones),
                self::tab('Sublets', fn () => SubletResource::getUrl('index'), fn () => SubletResource::canViewAny(), ['resources.sublets.*']),
                self::tab('Units', fn () => UnitResource::getUrl('index'), fn () => UnitResource::canViewAny(), ['resources.units.*']),
                self::tab('Member types', fn () => MemberTypeResource::getUrl('index'), fn () => MemberTypeResource::canViewAny(), ['resources.member-types.*']),
                self::tab('Check pass', fn () => CheckMemberCard::getUrl(), fn () => CheckMemberCard::canAccess(), ['pages.check-member-card']),
                self::tab('Vestide import', fn () => ImportVestideMutaties::getUrl(), fn () => ImportVestideMutaties::canAccess(), ['pages.import-vestide-mutaties']),
            ], $applications),

            self::workspace('rooms', 'Rooms', 'heroicon-o-calendar-days', [
                self::tab('Agenda', fn () => ReservationResource::getUrl('index'), fn () => ReservationAgenda::canAccess(), ['resources.reservations.index']),
                self::tab('Reservations', fn () => ReservationResource::getUrl('list'), fn () => ReservationResource::canViewAny(), ['resources.reservations.*'], fn () => ReservationResource::getNavigationBadge()),
                self::tab('Photos', fn () => ReservationCheckResource::getUrl('index'), fn () => ReservationCheckResource::canViewAny(), ['resources.reservation-checks.*'], fn () => ReservationCheckResource::getNavigationBadge()),
                self::tab('Heatmap', fn () => ReservationHeatmap::getUrl(), fn () => ReservationHeatmap::canAccess(), ['pages.reservation-heatmap']),
                self::tab('Rooms', fn () => RoomResource::getUrl('index'), fn () => RoomResource::canViewAny(), ['resources.rooms.*']),
                self::tab('Booking rules', fn () => ReservationPolicyResource::getUrl('index'), fn () => ReservationPolicyResource::canViewAny(), ['resources.reservation-policies.*']),
                self::tab('Room rules', fn () => DefaultRoomRules::getUrl(), fn () => DefaultRoomRules::canAccess(), ['pages.default-room-rules']),
            ], fn () => ReservationResource::getNavigationBadge()),

            self::workspace('activities', 'Activities', 'heroicon-o-sparkles', [
                self::tab('Calendar', fn () => AgendaItemResource::getUrl('index'), fn () => AgendaItemResource::canViewAny(), ['resources.agenda-items.index']),
                self::tab('Activities', fn () => AgendaItemResource::getUrl('list'), fn () => AgendaItemResource::canViewAny(), ['resources.agenda-items.*']),
                self::tab('Agendas', fn () => AgendaResource::getUrl('index'), fn () => AgendaResource::canViewAny(), ['resources.agendas.*']),
                self::tab('Question templates', fn () => QuestionTemplateResource::getUrl('index'), fn () => QuestionTemplateResource::canViewAny(), ['resources.question-templates.*']),
                self::tab('Announcements', fn () => AnnouncementResource::getUrl('index'), fn () => AnnouncementResource::canViewAny(), ['resources.announcements.*']),
                self::tab('Exports', fn () => AgendaExportResource::getUrl('index'), fn () => AgendaExportResource::canViewAny(), ['resources.agenda-exports.*']),
            ]),

            self::workspace('board', 'Board', 'heroicon-o-briefcase', [
                self::tab('ALV', fn () => GeneralMeetingResource::getUrl('index'), fn () => GeneralMeetingResource::canViewAny(), ['resources.general-meetings.*']),
                self::tab('Positions', fn () => BoardPositionResource::getUrl('index'), fn () => BoardPositionResource::canViewAny(), ['resources.board-positions.*']),
                self::tab('Who holds them', fn () => BoardPositionAssignmentResource::getUrl('index'), fn () => BoardPositionAssignmentResource::canViewAny(), ['resources.board-position-assignments.*']),
                self::tab('NDA signatures', fn () => BoardPositionSignatureResource::getUrl('index'), fn () => BoardPositionSignatureResource::canViewAny(), ['resources.board-position-signatures.*']),
                self::tab('Commissions', fn () => CommissionResource::getUrl('index'), fn () => CommissionResource::canViewAny(), ['resources.commissions.*']),
            ]),

            self::workspace('content', 'Content', 'heroicon-o-newspaper', [
                self::tab('Public pages', fn () => PublicPageResource::getUrl('index'), fn () => PublicPageResource::canViewAny(), ['resources.public-pages.*']),
                self::tab('Website menus', fn () => PublicMenus::getUrl(), fn () => PublicMenus::canAccess(), ['pages.public-menus']),
                self::tab('FAQ', fn () => FaqCategoryResource::getUrl('index'), fn () => FaqCategoryResource::canViewAny(), ['resources.faq-categories.*']),
                self::tab('Media', fn () => MediaResource::getUrl('index'), fn () => MediaResource::canViewAny(), ['resources.media.*']),
                self::tab('Sent emails', fn () => SentEmailResource::getUrl('index'), fn () => SentEmailResource::canViewAny(), ['resources.sent-emails.*']),
                self::tab('QR codes', fn () => QrCodeResource::getUrl('index'), fn () => QrCodeResource::canViewAny(), ['resources.qr-codes.*']),
                self::tab('Privacy policy', fn () => PrivacyPolicy::getUrl(), fn () => PrivacyPolicy::canAccess(), ['pages.privacy-policy']),
            ]),

            self::workspace('system', 'System', 'heroicon-o-cog-6-tooth', [
                self::tab('Activity log', fn () => ActivityLogResource::getUrl('index'), fn () => ActivityLogResource::canViewAny(), ['resources.activity-logs.*']),
                self::tab('Roles', fn () => RoleResource::getUrl('index'), fn () => RoleResource::canViewAny(), ['resources.shield.roles.*']),
            ]),
        ];
    }

    /**
     * The sidebar: one entry per workspace the admin can see anything in,
     * leading to its first tab they can open.
     */
    public static function navigation(NavigationBuilder $builder): NavigationBuilder
    {
        $items = [];

        foreach (self::all() as $sort => $workspace) {
            $tabs = self::visibleTabs($workspace);

            if ($tabs === []) {
                continue;
            }

            $items[] = NavigationItem::make($workspace['label'])
                ->icon($workspace['icon'])
                ->url(($tabs[0]['url'])())
                ->isActiveWhen(fn (): bool => (self::locate()['workspace']['key'] ?? null) === $workspace['key'])
                ->badge($workspace['badge'] ? ($workspace['badge'])() : null, 'warning')
                ->sort($sort);
        }

        return $builder->items($items);
    }

    /**
     * The workspace the current page belongs to, with its visible tabs and
     * which one is open - or null on a page outside every workspace.
     *
     * @return array{key: string, label: string, tabs: list<array{label: string, url: string, active: bool, badge: ?string}>}|null
     */
    public static function current(): ?array
    {
        $located = self::locate();

        if ($located === null) {
            return null;
        }

        $workspace = $located['workspace'];
        $activeLabel = $workspace['tabs'][$located['tab']]['label'];

        return [
            'key' => $workspace['key'],
            'label' => $workspace['label'],
            'tabs' => array_map(fn (array $tab): array => [
                'label' => $tab['label'],
                'url' => ($tab['url'])(),
                'active' => $tab['label'] === $activeLabel,
                'badge' => $tab['badge'] ? ($tab['badge'])() : null,
            ], self::visibleTabs($workspace)),
        ];
    }

    /**
     * Which workspace and tab the current route belongs to. Worked out once
     * per request: the sidebar asks for every entry.
     *
     * @return array{workspace: array, tab: int}|null
     */
    private static function locate(): ?array
    {
        return once(function (): ?array {
            $route = (string) request()->route()?->getName();
            $prefix = 'filament.admin.';

            if (! str_starts_with($route, $prefix)) {
                return null;
            }

            $route = substr($route, strlen($prefix));
            $best = null;

            foreach (self::all() as $workspace) {
                foreach ($workspace['tabs'] as $index => $tab) {
                    foreach ($tab['routes'] as $pattern) {
                        if (! self::matches($route, $pattern)) {
                            continue;
                        }

                        // An exact route name beats a wildcard: /reservations
                        // is the Agenda tab even though reservations.* is
                        // the Reservations tab.
                        $score = str_ends_with($pattern, '*') ? strlen($pattern) : 1000 + strlen($pattern);

                        if ($best === null || $score > $best['score']) {
                            $best = ['score' => $score, 'workspace' => $workspace, 'tab' => $index];
                        }
                    }
                }
            }

            return $best === null ? null : ['workspace' => $best['workspace'], 'tab' => $best['tab']];
        });
    }

    private static function matches(string $route, string $pattern): bool
    {
        return str_ends_with($pattern, '*')
            ? str_starts_with($route, substr($pattern, 0, -1))
            : $route === $pattern;
    }

    private static function visibleTabs(array $workspace): array
    {
        return array_values(array_filter($workspace['tabs'], fn (array $tab): bool => (bool) ($tab['visible'])()));
    }

    private static function workspace(string $key, string $label, string $icon, array $tabs, ?Closure $badge = null): array
    {
        return compact('key', 'label', 'icon', 'tabs', 'badge');
    }

    private static function tab(string $label, Closure $url, Closure $visible, array $routes, ?Closure $badge = null): array
    {
        return compact('label', 'url', 'visible', 'routes', 'badge');
    }

    private static function count(int $count): ?string
    {
        return $count > 0 ? (string) $count : null;
    }
}
