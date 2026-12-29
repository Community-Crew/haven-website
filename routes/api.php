<?php

use App\Http\Controllers\Api\Activity\ActivityCheckInController;
use App\Http\Controllers\Api\Activity\ActivityParticipantsController;
use App\Http\Controllers\Api\Activity\ActivityRegistrationController;
use App\Http\Controllers\Api\Activity\CheckInActivitiesController;
use App\Http\Controllers\Api\Activity\MyActivityRegistrationsController;
use App\Http\Controllers\Api\Agenda\AgendaIndexController;
use App\Http\Controllers\Api\Agenda\AgendaShowController;
use App\Http\Controllers\Api\Announcement\AnnouncementIndexController;
use App\Http\Controllers\Api\Board\BoardIndexController;
use App\Http\Controllers\Api\Calendar\CalendarFeedController;
use App\Http\Controllers\Api\Calendar\UserCalendarFeedController;
use App\Http\Controllers\Api\Discord\DiscordCallbackController;
use App\Http\Controllers\Api\Faq\FaqIndexController;
use App\Http\Controllers\Api\Faq\UserFaqController;
use App\Http\Controllers\Api\GeneralMeeting\GeneralMeetingIndexController;
use App\Http\Controllers\Api\GeneralMeeting\GeneralMeetingRemoteAttendanceController;
use App\Http\Controllers\Api\GeneralMeeting\GeneralMeetingScanController;
use App\Http\Controllers\Api\GeneralMeeting\GeneralMeetingShowController;
use App\Http\Controllers\Api\GeneralMeeting\GeneralMeetingVoteController;
use App\Http\Controllers\Api\Health\HealthShowController;
use App\Http\Controllers\Api\Media\MediaShowController;
use App\Http\Controllers\Api\MemberCard\GoogleWalletSaveController;
use App\Http\Controllers\Api\MemberCard\MemberCardCheckController;
use App\Http\Controllers\Api\MemberCard\MemberCardResetController;
use App\Http\Controllers\Api\MemberCard\MemberCardShowController;
use App\Http\Controllers\Api\PrivacyPolicy\PrivacyPolicyAcceptController;
use App\Http\Controllers\Api\PrivacyPolicy\PrivacyPolicyShowController;
use App\Http\Controllers\Api\PublicPage\PublicPageIndexController;
use App\Http\Controllers\Api\PublicPage\PublicPagePreviewController;
use App\Http\Controllers\Api\PublicPage\PublicPageShowController;
use App\Http\Controllers\Api\PublicSite\PublicHtmlController;
use App\Http\Controllers\Api\PublicSite\PublicSharePreviewController;
use App\Http\Controllers\Api\PublicSite\PublicSitemapController;
use App\Http\Controllers\Api\PublicSite\PublicSiteShowController;
use App\Http\Controllers\Api\Reservation\MissedPhotosAcknowledgeController;
use App\Http\Controllers\Api\Reservation\MissedPhotosIndexController;
use App\Http\Controllers\Api\Reservation\ReservationCancelController;
use App\Http\Controllers\Api\Reservation\ReservationChallengeController;
use App\Http\Controllers\Api\Reservation\ReservationCheckInController;
use App\Http\Controllers\Api\Reservation\ReservationCheckOutController;
use App\Http\Controllers\Api\Reservation\ReservationStoreController;
use App\Http\Controllers\Api\Reservation\ReservationUpdateController;
use App\Http\Controllers\Api\Room\RoomIndexController;
use App\Http\Controllers\Api\Room\RoomPolicyController;
use App\Http\Controllers\Api\Room\RoomReservationIndexController;
use App\Http\Controllers\Api\Room\RoomRulesController;
use App\Http\Controllers\Api\Room\RoomShowController;
use App\Http\Controllers\Api\Sublet\SubletEndController;
use App\Http\Controllers\Api\Sublet\SubletStoreController;
use App\Http\Controllers\Api\User\AccountDeleteController;
use App\Http\Controllers\Api\User\ActivateAccountController;
use App\Http\Controllers\Api\User\DiscordLinkStartController;
use App\Http\Controllers\Api\User\DiscordUnlinkController;
use App\Http\Controllers\Api\User\MembershipApplicationController;
use App\Http\Controllers\Api\User\MembershipDocumentsController;
use App\Http\Controllers\Api\User\PhoneVerificationStartController;
use App\Http\Controllers\Api\User\ReservationController;
use App\Http\Controllers\Api\User\UserContactDetailsUpdateController;
use App\Http\Controllers\Api\User\UserController;
use App\Http\Controllers\Api\User\UserSettingsShowController;
use App\Http\Controllers\Api\User\UserSettingsUpdateController;
use App\Http\Controllers\Api\Webhook\WhatsAppWebhookController;
use App\Http\Middleware\EnsureUserAcceptedPrivacyPolicy;
use App\Http\Middleware\EnsureUserCanManageMembership;
use App\Http\Middleware\EnsureUserIsActivated;
use App\Http\Middleware\UseUserLocale;
use App\Http\Middleware\ValidateKeycloakToken;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['message' => 'pong']);
});

Route::get('/health', HealthShowController::class)->name('api.health');

Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('api.webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->name('api.webhooks.whatsapp.receive');

// Discord's OAuth redirect: registered as-is in the Discord developer
// portal, so keep the path stable.
Route::get('/discord/callback', DiscordCallbackController::class)->name('api.discord.callback')
    ->middleware('throttle:30,1');

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Rooms
    Route::get('/rooms', RoomIndexController::class)->name('rooms.index');
    Route::get('/rooms/{room}', RoomShowController::class)->name('rooms.show');

    // Agendas
    Route::get('/agendas', AgendaIndexController::class)->name('agendas.index');
    Route::get('/agendas/{agenda}', AgendaShowController::class)->name('agendas.show');

    // Board
    Route::get('/board', BoardIndexController::class)->name('board.index');

    // Media
    Route::get('/media/{media:uuid}', MediaShowController::class)->name('media.show');

    // FAQ
    Route::get('/faq', FaqIndexController::class)->name('faq.index');

    // Pages of the public website
    Route::get('/site', PublicSiteShowController::class)->name('site.show');
    Route::get('/sitemap.xml', PublicSitemapController::class)->name('sitemap');
    Route::get('/share/{slug?}', PublicSharePreviewController::class)->name('share-preview');
    Route::get('/html/{part}', PublicHtmlController::class)->name('public-html')->whereIn('part', ['head', 'body']);
    Route::get('/pages', PublicPageIndexController::class)->name('pages.index');
    Route::get('/page-previews/{publicPage}', PublicPagePreviewController::class)->name('pages.preview')
        ->middleware('signed:relative');
    Route::get('/pages/{slug}', PublicPageShowController::class)->name('pages.show');

    // Privacy Policy
    Route::get('/privacy-policy', PrivacyPolicyShowController::class)->name('privacy-policy.show');

    // Someone's personal calendar link, fetched by calendar apps: the
    // secret in the URL is the only key (see CalendarFeedService).
    Route::get('/calendar/{token}.ics', CalendarFeedController::class)->name('calendar.feed')
        ->where('token', '[A-Za-z0-9]{40}')
        ->middleware('throttle:60,1');
});

Route::prefix('v1')->name('api.v1.')->middleware([ValidateKeycloakToken::class, UseUserLocale::class])->group(function () {
    // User
    Route::get('/user', UserController::class)->name('user.show');
    // Deliberately outside every gate below: anyone - paused, moved out,
    // not yet activated, policy not accepted - can delete their account.
    Route::delete('/user', AccountDeleteController::class)->name('user.destroy')
        ->middleware('throttle:reservation-writes');

    // Outside the activation/privacy-policy gate below, so the language can
    // be switched on those screens too.
    Route::get('/user/settings', UserSettingsShowController::class)->name('user.settings.show');
    Route::patch('/user/settings', UserSettingsUpdateController::class)->name('user.settings.update');

    // Not behind the gates below either: it only leaves out what someone
    // may not see.
    Route::get('/user/faq', UserFaqController::class)->name('user.faq.index')
        ->middleware('throttle:reservation-reads');

    Route::post('/user/activate', ActivateAccountController::class)->name('user.activate');

    // Callable regardless of activation/acceptance status, so a user stuck
    // behind EnsureUserAcceptedPrivacyPolicy below can actually clear it.
    Route::post('/privacy-policy/accept', PrivacyPolicyAcceptController::class)->name('privacy-policy.accept');

    // Also open to former residents, who can stay on as a beneficiary.
    Route::middleware([EnsureUserAcceptedPrivacyPolicy::class, EnsureUserCanManageMembership::class])->group(function () {
        Route::patch('/user/contact-details', UserContactDetailsUpdateController::class)->name('user.contact-details.update')
            ->middleware('throttle:reservation-writes');
        Route::post('/user/phone-verification', PhoneVerificationStartController::class)->name('user.phone-verification.start')
            ->middleware('throttle:reservation-writes');
        // Members who moved out keep Discord too, hence this group.
        Route::post('/user/discord', DiscordLinkStartController::class)->name('user.discord.link')
            ->middleware('throttle:reservation-writes');
        Route::delete('/user/discord', DiscordUnlinkController::class)->name('user.discord.unlink')
            ->middleware('throttle:reservation-writes');
        Route::get('/membership-documents', MembershipDocumentsController::class)->name('membership-documents.index')
            ->middleware('throttle:reservation-reads');
        Route::post('/user/membership-application', MembershipApplicationController::class)->name('user.membership-application.store')
            ->middleware('throttle:reservation-writes');

        // Beneficiaries and ereleden are members too, so not activation-gated.
        Route::get('/user/member-card', MemberCardShowController::class)->name('user.member-card.show')
            ->middleware('throttle:reservation-reads');
        Route::post('/user/member-card/reset', MemberCardResetController::class)->name('user.member-card.reset')
            ->middleware('throttle:reservation-writes');
        Route::post('/user/member-card/google-wallet', GoogleWalletSaveController::class)->name('user.member-card.google-wallet')
            ->middleware('throttle:reservation-writes');
        Route::post('/member-card/check', MemberCardCheckController::class)->name('member-card.check')
            ->middleware('throttle:reservation-reads');
    });

    // Activities: not behind EnsureUserIsActivated, since some are open to
    // members who moved out or to everyone; who may sign up is checked per
    // activity.
    Route::middleware([EnsureUserAcceptedPrivacyPolicy::class])->group(function () {
        Route::get('/announcements', AnnouncementIndexController::class)->name('announcements.index')
            ->middleware('throttle:reservation-reads');
        Route::get('/user/calendar-feed', [UserCalendarFeedController::class, 'show'])->name('user.calendar-feed.show')
            ->middleware('throttle:reservation-reads');
        Route::post('/user/calendar-feed/reset', [UserCalendarFeedController::class, 'reset'])->name('user.calendar-feed.reset')
            ->middleware('throttle:reservation-writes');
        Route::get('/activities/me', MyActivityRegistrationsController::class)->name('activities.me')
            ->middleware('throttle:reservation-reads');
        Route::get('/agenda-items/{agendaItem:id}/registration', [ActivityRegistrationController::class, 'show'])->name('activities.registration.show')
            ->middleware('throttle:reservation-reads');
        Route::post('/agenda-items/{agendaItem:id}/registration', [ActivityRegistrationController::class, 'store'])->name('activities.registration.store')
            ->middleware('throttle:reservation-writes');
        Route::patch('/agenda-items/{agendaItem:id}/registration', [ActivityRegistrationController::class, 'update'])->name('activities.registration.update')
            ->middleware('throttle:reservation-writes');
        Route::delete('/agenda-items/{agendaItem:id}/registration', [ActivityRegistrationController::class, 'destroy'])->name('activities.registration.destroy')
            ->middleware('throttle:reservation-writes');
        Route::get('/agenda-items/{agendaItem:id}/participants', ActivityParticipantsController::class)->name('activities.participants')
            ->middleware('throttle:reservation-reads');
        Route::get('/activities/check-in', CheckInActivitiesController::class)->name('activities.check-in.index')
            ->middleware('throttle:reservation-reads');
        Route::post('/agenda-items/{agendaItem:id}/check-in', ActivityCheckInController::class)->name('activities.check-in')
            ->middleware('throttle:reservation-reads');

        // General meetings (ALV): members see them and their minutes; the
        // board scans passes at the door.
        Route::get('/general-meetings', GeneralMeetingIndexController::class)->name('general-meetings.index')
            ->middleware('throttle:reservation-reads');
        Route::get('/general-meetings/{generalMeeting}', GeneralMeetingShowController::class)->name('general-meetings.show')
            ->middleware('throttle:reservation-reads');
        Route::post('/general-meetings/{generalMeeting}/remote', [GeneralMeetingRemoteAttendanceController::class, 'store'])->name('general-meetings.remote.store')
            ->middleware('throttle:reservation-reads');
        Route::delete('/general-meetings/{generalMeeting}/remote', [GeneralMeetingRemoteAttendanceController::class, 'destroy'])->name('general-meetings.remote.destroy')
            ->middleware('throttle:reservation-reads');
        Route::post('/general-meeting-ballots/{ballot}/votes', GeneralMeetingVoteController::class)->name('general-meeting-ballots.vote')
            ->middleware('throttle:reservation-reads');
        Route::post('/general-meetings/{generalMeeting}/scan', GeneralMeetingScanController::class)->name('general-meetings.scan')
            ->middleware('throttle:reservation-reads');
    });

    // Not behind EnsureUserIsActivated: a resident whose access is paused
    // for their sublet must still be able to end it.
    Route::middleware([EnsureUserAcceptedPrivacyPolicy::class])->group(function () {
        Route::post('/user/sublet', SubletStoreController::class)->name('user.sublet.store')
            ->middleware('throttle:reservation-writes');
        Route::delete('/user/sublet', SubletEndController::class)->name('user.sublet.end');
    });

    Route::middleware([EnsureUserAcceptedPrivacyPolicy::class, EnsureUserIsActivated::class])->group(function () {
        // Reservation
        Route::get('/reservations/me', ReservationController::class)->name('user.reservations.index');
        Route::get('/reservations/me/missed-photos', MissedPhotosIndexController::class)->name('user.reservations.missed-photos.index')
            ->middleware('throttle:reservation-reads');
        Route::post('/reservations/me/missed-photos/acknowledge', MissedPhotosAcknowledgeController::class)->name('user.reservations.missed-photos.acknowledge')
            ->middleware('throttle:reservation-writes');
        Route::post('/reservations/challenge', ReservationChallengeController::class)->name('reservations.challenge')
            ->middleware('throttle:reservation-challenges');
        Route::post('/reservations', ReservationStoreController::class)->name('reservations.store')
            ->middleware('throttle:reservation-writes');
        Route::patch('/reservations/{reservation}/cancel', ReservationCancelController::class)->name('reservations.cancel')
            ->middleware('throttle:reservation-writes');
        Route::put('/reservations/{reservation}', [ReservationUpdateController::class, '__invoke'])->name('reservations.update')
            ->middleware('throttle:reservation-writes');
        Route::post('/reservations/{reservation}/check-in', ReservationCheckInController::class)->name('reservations.check-in')
            ->middleware('throttle:reservation-writes');
        Route::post('/reservations/{reservation}/check-out', ReservationCheckOutController::class)->name('reservations.check-out')
            ->middleware('throttle:reservation-writes');

        // Rooms
        Route::get('/rooms/{room:id}/reservations',
            RoomReservationIndexController::class)->name('rooms.reservations.index')
            ->middleware('throttle:reservation-reads');
        Route::get('/rooms/{room:id}/weekly-schedule', RoomPolicyController::class)->name('rooms.policy.index')
            ->middleware('throttle:reservation-reads');
        Route::get('/rooms/{room:id}/rules', RoomRulesController::class)->name('rooms.rules.show')
            ->middleware('throttle:reservation-reads');
    });
});
