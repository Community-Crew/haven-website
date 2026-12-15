<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\MembershipStatus;
use App\Filament\Resources\MemberTypes\MemberTypeResource;
use App\Filament\Resources\Sublets\SubletResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\AppSetting;
use App\Models\Membership;
use App\Models\MembershipDocument;
use App\Models\Sublet;
use App\Models\User;
use App\Services\PhoneVerificationService;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected static ?string $title = 'Members & users';

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('verifyMembers')
                ->label('Verify members')
                ->icon(Heroicon::Identification)
                ->badge(fn () => Membership::readyForReview()->count() ?: null)
                ->badgeColor('warning')
                ->url(fn () => UserResource::getUrl('verify'))
                ->visible(fn () => VerifyMembers::canAccess()),
            Action::make('memberTypes')
                ->label('Member types')
                ->icon(Heroicon::Tag)
                ->color('gray')
                ->url(fn () => MemberTypeResource::getUrl('index'))
                ->visible(fn () => MemberTypeResource::canViewAny()),
            Action::make('sublets')
                ->label('Sublets')
                ->icon(Heroicon::OutlinedKey)
                ->color('gray')
                ->badge(fn () => Sublet::query()->running()->count() ?: null)
                ->url(fn () => SubletResource::getUrl('index'))
                ->visible(fn () => SubletResource::canViewAny()),
            Action::make('toggleApplications')
                ->label(fn () => AppSetting::membershipApplicationsOpen() ? 'Applications: open' : 'Applications: closed')
                ->icon(fn () => AppSetting::membershipApplicationsOpen() ? Heroicon::LockOpen : Heroicon::LockClosed)
                ->color(fn () => AppSetting::membershipApplicationsOpen() ? 'gray' : 'warning')
                ->visible(fn () => (bool) Auth::user()?->can('Update:Membership'))
                ->requiresConfirmation()
                ->modalHeading(fn () => AppSetting::membershipApplicationsOpen() ? 'Close membership applications?' : 'Open membership applications?')
                ->modalDescription(fn () => AppSetting::membershipApplicationsOpen()
                    ? 'Nobody can apply from the app until you open them again; the app shows that applying isn\'t possible. Applications already in, and pending memberships the board created, can still be completed.'
                    : 'Residents and former residents can apply from the app again.')
                ->modalSubmitActionLabel(fn () => AppSetting::membershipApplicationsOpen() ? 'Close applications' : 'Open applications')
                ->action(function () {
                    $open = ! AppSetting::membershipApplicationsOpen();
                    AppSetting::set(AppSetting::MEMBERSHIP_APPLICATIONS_OPEN, $open);

                    Notification::make()->title($open ? 'Membership applications opened' : 'Membership applications closed')->success()->send();
                }),
            Action::make('togglePhoneVerification')
                ->label(fn () => AppSetting::phoneVerificationRequired() ? 'Phone verification: required' : 'Phone verification: optional')
                ->icon(Heroicon::DevicePhoneMobile)
                ->color('gray')
                ->visible(fn () => (bool) Auth::user()?->can('Update:Membership'))
                ->requiresConfirmation()
                ->modalHeading(fn () => AppSetting::phoneVerificationRequired() ? 'Make phone verification optional?' : 'Require phone verification?')
                ->modalDescription(fn () => AppSetting::phoneVerificationRequired()
                    ? 'Residents can reserve again with any real-looking phone number.'
                    : (app(PhoneVerificationService::class)->enabled()
                        ? 'Residents can only reserve after verifying their phone number over WhatsApp. The app asks them to when they try to reserve.'
                        : 'WhatsApp isn\'t set up on the server (WHATSAPP_NUMBER / WHATSAPP_APP_SECRET), so nobody could verify - turn this on once it is.'))
                ->modalSubmitAction(fn ($action) => $action->disabled(! AppSetting::phoneVerificationRequired() && ! app(PhoneVerificationService::class)->enabled()))
                ->modalSubmitActionLabel(fn () => AppSetting::phoneVerificationRequired() ? 'Make optional' : 'Require')
                ->action(function () {
                    $required = ! AppSetting::phoneVerificationRequired();
                    AppSetting::set(AppSetting::PHONE_VERIFICATION_REQUIRED, $required);

                    Notification::make()->title($required ? 'Phone verification required' : 'Phone verification optional')->success()->send();
                }),
            Action::make('membershipDocuments')
                ->label('Statutes & house rules')
                ->icon(Heroicon::DocumentText)
                ->color('gray')
                ->visible(fn () => (bool) Auth::user()?->can('Update:Membership'))
                ->modalWidth(Width::FiveExtraLarge)
                ->modalDescription('Residents accept these when applying. Changing the text saves a new version; earlier acceptances keep pointing at the version they accepted.')
                ->fillForm(fn () => [
                    'statutes' => MembershipDocument::current(MembershipDocument::STATUTES)?->content,
                    'rules' => MembershipDocument::current(MembershipDocument::RULES)?->content,
                ])
                ->schema([
                    RichEditor::make('statutes')->label('Statutes')->required(),
                    RichEditor::make('rules')->label('House rules (huishoudelijk reglement)')->required(),
                ])
                ->action(function (array $data) {
                    MembershipDocument::publish(MembershipDocument::STATUTES, $data['statutes'], Auth::user());
                    MembershipDocument::publish(MembershipDocument::RULES, $data['rules'], Auth::user());

                    Notification::make()->title('Statutes and house rules saved')->success()->send();
                }),
        ];
    }

    /**
     * "Possibly moved out" is the review list for residents who left without
     * a Vestide import catching it (see User::scopePossiblyMovedOut) - an
     * admin confirms each with "Mark as moved out", which emails them.
     */
    public function getTabs(): array
    {
        $possiblyMovedOut = User::possiblyMovedOut()->count();

        return [
            'all' => Tab::make('All'),
            'applications' => Tab::make('Applications')
                // Only what the board can act on; the rest waits on the applicant.
                ->badge(fn () => Membership::readyForReview()->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereHas('memberships', fn (Builder $membership) => $membership->where('status', MembershipStatus::PENDING))
                    ->orderByDesc(Membership::query()
                        ->selectRaw('documents_accepted_at is not null')
                        ->whereColumn('memberships.user_id', 'users.id')
                        ->where('status', MembershipStatus::PENDING)
                        ->limit(1))),
            // Ereleden and begunstigers are a filter within this tab.
            'members' => Tab::make('Members')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('memberships', fn (Builder $membership) => $membership
                    ->whereIn('status', [MembershipStatus::ACTIVE, MembershipStatus::SUSPENDED]))),
            'residents' => Tab::make('Residents')
                ->modifyQueryUsing(fn (Builder $query) => $query->currentResidents()),
            // Only there when there's something to review. Stays while it's
            // open, so handling the last person doesn't pull the tab away.
            ...($possiblyMovedOut > 0 || $this->activeTab === 'possibly_moved_out' ? [
                'possibly_moved_out' => Tab::make('Possibly moved out')
                    ->badge($possiblyMovedOut ?: null)
                    ->badgeColor('warning')
                    ->modifyQueryUsing(fn (Builder $query) => $query->possiblyMovedOut()),
            ] : []),
            'moved_out' => Tab::make('Moved out')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('moved_out_at')),
        ];
    }
}
