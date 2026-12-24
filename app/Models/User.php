<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use App\Jobs\SyncGoogleWalletPass;
use App\Services\ResidentOffboardingService;
use App\Support\Phone;
use App\Traits\Auditable;
use App\Traits\HasMedia;
use App\Traits\ToleratesUnreadableEncryption;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, HasMedia, HasRoles, Notifiable, ToleratesUnreadableEncryption;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    /**
     * Locales the app and mails are translated into - see lang/.
     */
    public const LOCALES = ['nl', 'en'];

    /**
     * 'system' follows the device's prefers-color-scheme.
     */
    public const THEMES = ['system', 'light', 'dark'];

    /**
     * A photo of the person, so whoever checks a pass at the door can see it
     * is really theirs. Only the board sees it (this permission, granted to
     * the global board positions' roles), on the profile and when scanning.
     */
    public const PHOTO_COLLECTION = 'user-photo';

    public const PHOTO_PERMISSION = 'ViewPhoto:User';

    /**
     * Mirror the column defaults, so a freshly created user (not reloaded
     * from the database) has them too.
     */
    protected $attributes = [
        'locale' => 'nl',
        'theme' => 'system',
    ];

    protected $fillable = [
        'name',
        'email',
        'keycloak_id',
        'unit_id',
        'previous_unit_id',
        'activated_at',
        'locale',
        'theme',
        'privacy_policy_accepted_at',
        'moved_out_at',
        'anonymized_at',
        'phone',
        'phone_verified_at',
        'discord_id',
        'discord_username',
        'discord_linked_at',
        'birth_date',
        'access_tag_hash',
        'postal_address',
        'preferences',
    ];

    protected $casts = [
        'postal_address' => 'encrypted:array',
        'phone' => 'encrypted',
        // Y-m-d string: there's no encrypted date cast.
        'birth_date' => 'encrypted',
        'phone_verified_at' => 'datetime',
        'discord_linked_at' => 'datetime',
        'pass_secret' => 'encrypted',
        'calendar_token' => 'encrypted',
        'google_wallet_issued_at' => 'datetime',
        'activated_at' => 'datetime',
        'privacy_policy_accepted_at' => 'datetime',
        'moved_out_at' => 'datetime',
        'anonymized_at' => 'datetime',
        'preferences' => 'array',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'remember_token',
        'pass_secret',
        'calendar_token',
        'calendar_token_hash',
        'phone',
        'phone_hash',
        'birth_date',
        'access_tag_hash',
        'postal_address',
    ];

    protected array $runtimeGroups = [];

    /**
     * A scanned tag/key is only ever compared, so only a keyed hash is kept:
     * a database leak then doesn't hand out UIDs that could be cloned.
     * Readers differ in separators and case, so those are normalized away.
     */
    public static function hashAccessTag(string $tag): string
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $tag));

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }

    /**
     * Phone numbers are stored encrypted; this keyed hash of the (already
     * E.164) number is what gets compared instead - for numbers shared
     * between accounts and for looking someone up by number.
     */
    public static function hashPhone(?string $phone): ?string
    {
        if (blank($phone)) {
            return null;
        }

        return hash_hmac('sha256', 'phone:'.$phone, (string) config('app.key'));
    }

    /**
     * Accounts whose number is also on another account.
     */
    public function scopeWithSharedPhone(Builder $query): Builder
    {
        return $query->whereIn('phone_hash', fn ($sub) => $sub
            ->select('phone_hash')
            ->from('users')
            ->whereNotNull('phone_hash')
            ->groupBy('phone_hash')
            ->havingRaw('COUNT(*) > 1'));
    }

    protected static function booted(): void
    {
        // A verification is for one number: changing it (or clearing it on
        // offboarding) needs a new one, unless the change is the
        // verification itself (PhoneVerificationService sets both).
        static::saving(function (User $user) {
            if ($user->isDirty('phone') && ! $user->isDirty('phone_verified_at')) {
                $user->phone_verified_at = null;
            }

            if ($user->isDirty('phone')) {
                $user->phone_hash = self::hashPhone($user->phone);
            }
        });

        // Moving in or out changes what their Haven pass says, or ends it.
        static::updated(function (User $user) {
            if ($user->google_wallet_issued_at && $user->wasChanged(['activated_at', 'moved_out_at', 'anonymized_at'])) {
                SyncGoogleWalletPass::dispatch($user);
            }
        });
    }

    /**
     * Good enough to reserve with: verified over WhatsApp (which trumps the
     * made-up-number check - someone can really have 06 12345678), or, while
     * verification isn't required, at least a real-looking number.
     */
    public function hasUsablePhone(): bool
    {
        if ($this->phone_verified_at && filled($this->phone)) {
            return true;
        }

        return ! AppSetting::phoneVerificationRequired() && Phone::isReal($this->phone);
    }

    public function hasCompleteMemberDetails(): bool
    {
        return filled($this->phone)
            && filled($this->birth_date)
            && (! $this->moved_out_at || filled($this->postal_address));
    }

    /**
     * An open beneficiary or honorary membership is why a former resident's
     * data stays: see scopeDueForAnonymization().
     */
    public function hasRetainedMembership(): bool
    {
        return $this->memberships()
            ->whereIn('status', MembershipStatus::open())
            ->whereHas('memberType', fn (Builder $type) => $type->keepsDataAfterMoveOut())
            ->exists();
    }

    /**
     * For someone who's a resident again: residents are members, not
     * beneficiaries.
     */
    public function endBeneficiaryMemberships(): void
    {
        $this->openBeneficiaryMemberships()->get()->each(fn (Membership $membership) => $membership->update([
            'status' => MembershipStatus::ENDED,
            'ended_at' => now()->toDateString(),
        ]));
    }

    private function openBeneficiaryMemberships(): HasMany
    {
        return $this->memberships()
            ->whereIn('status', MembershipStatus::open())
            ->whereHas('memberType', fn (Builder $type) => $type->where('is_beneficiary', true));
    }

    public function scopeDueForAnonymization(Builder $query): Builder
    {
        return $query
            ->whereNull('anonymized_at')
            ->where('moved_out_at', '<=', now()->subDays(ResidentOffboardingService::RETENTION_DAYS))
            ->whereDoesntHave('memberships', fn (Builder $membership) => $membership
                ->whereIn('status', MembershipStatus::open())
                ->whereHas('memberType', fn (Builder $type) => $type->keepsDataAfterMoveOut()));
    }

    /**
     * Used by Mail::to($user)->send(...) to pick the mail's language - see
     * the 'locale' migration for why it's a stored column rather than
     * derived from Keycloak/Accept-Language on every send.
     */
    public function preferredLocale(): string
    {
        return $this->locale;
    }

    /**
     * True once the user has accepted a privacy policy no older than the
     * one currently in force - see EnsureUserAcceptedPrivacyPolicy.
     */
    public function hasAcceptedCurrentPrivacyPolicy(): bool
    {
        if (! $this->privacy_policy_accepted_at) {
            return false;
        }

        return $this->privacy_policy_accepted_at->greaterThanOrEqualTo(
            PrivacyPolicy::current()->updated_at
        );
    }

    /**
     * Moved out (waiting out the retention period) or already anonymized -
     * either way, no longer someone the app should be in touch with, apart
     * from the move-out notice itself. See ResidentOffboardingService.
     */
    public function isFormerResident(): bool
    {
        return $this->moved_out_at !== null || $this->anonymized_at !== null;
    }

    /**
     * When app:anonymize-former-residents will wipe this user's personal
     * data, or null if they haven't moved out.
     */
    public function anonymizesAt(): ?Carbon
    {
        return $this->moved_out_at?->copy()->addDays(ResidentOffboardingService::RETENTION_DAYS);
    }

    /**
     * Lives at Haven right now, the same test EnsureUserIsActivated makes:
     * activated, not moved out, their own unit not sublet, and as a
     * subletter only once the sublet has started.
     */
    public function isCurrentResident(): bool
    {
        if (! $this->activated_at || $this->isFormerResident() || $this->pausingSublet()) {
            return false;
        }

        $sublet = $this->subletIn;

        return ! $sublet || $sublet->hasStarted();
    }

    public function scopeCurrentResidents(Builder $query): Builder
    {
        return $query->whereNotNull('activated_at')->whereNull('moved_out_at')->whereNull('anonymized_at');
    }

    public function scopeFormerResidents(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNotNull('moved_out_at')->orWhereNotNull('anonymized_at'));
    }

    /**
     * Candidates for the Users list's "Possibly moved out" review tab, not
     * yet marked as moved out:
     * - deactivated but with reservation history (so they *were* a resident
     *   - e.g. cleared by a Vestide import before moved_out_at existed), or
     * - still activated, but no login or reservation in $months months.
     */
    public function scopePossiblyMovedOut(Builder $query, int $months = 6): Builder
    {
        $since = now()->subMonths($months);

        return $query
            ->whereNull('moved_out_at')
            ->whereNull('anonymized_at')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNull('activated_at')->whereHas('reservations'))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotNull('activated_at')
                    ->where('activated_at', '<', $since)
                    ->whereDoesntHave('reservations', fn (Builder $query) => $query->where('start_at', '>=', $since))
                    ->whereNotExists(fn ($query) => $query
                        ->from('activity_log')
                        ->where('log_name', 'auth')
                        ->where('event', 'login')
                        ->where('causer_type', (new static)->getMorphClass())
                        ->whereColumn('causer_id', 'users.id')
                        ->where('created_at', '>=', $since))));
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Sublets of their own unit they created, newest first.
     */
    public function subletsOut(): HasMany
    {
        return $this->hasMany(Sublet::class, 'resident_id')->latest();
    }

    /**
     * The sublet they live in as subletter, while it lasts.
     */
    public function subletIn(): HasOne
    {
        return $this->hasOne(Sublet::class, 'subletter_id')->whereNull('ended_at');
    }

    public function openSubletOut(): ?Sublet
    {
        return $this->subletsOut()->open()->first();
    }

    /**
     * Their unit is sublet right now, so their own access is paused.
     */
    public function pausingSublet(): ?Sublet
    {
        return $this->subletsOut()->running()->first();
    }

    public function isSubletter(): bool
    {
        return $this->subletIn()->exists();
    }

    /**
     * Where they lived before being marked as moved out - only kept until
     * that's undone or their data is anonymized.
     */
    public function previousUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'previous_unit_id');
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Check-ins/outs on this user's reservations - including auto-rejected
     * missed check-outs, which nobody submitted.
     */
    public function reservationChecks(): HasManyThrough
    {
        return $this->hasManyThrough(ReservationCheck::class, Reservation::class);
    }

    public function organisations(): BelongsToMany
    {
        return $this->belongsToMany(Organisation::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function boardPositionSignatures(): HasMany
    {
        return $this->hasMany(BoardPositionSignature::class);
    }

    public function boardPositionAssignments(): HasMany
    {
        return $this->hasMany(BoardPositionAssignment::class);
    }

    public function photo(): ?Media
    {
        return $this->mediaCollection(self::PHOTO_COLLECTION)->first();
    }

    /**
     * A short-lived signed link to the photo, for $viewer only if they may
     * see it - never through the permanent /media/{uuid} route.
     */
    public function photoUrlFor(?self $viewer): ?string
    {
        if (! $viewer?->can(self::PHOTO_PERMISSION)) {
            return null;
        }

        return $this->photo()?->temporaryUrl();
    }

    /**
     * Replaces the photo. The old one is deleted outright rather than left
     * for the unused-media cleanup: it's personal and nothing else uses it.
     */
    public function setPhoto(?Media $media): void
    {
        $old = $this->mediaCollection(self::PHOTO_COLLECTION)->get();

        $this->syncMediaCollection(self::PHOTO_COLLECTION, $media ? [$media->id] : []);

        $old->reject(fn (Media $file) => $file->is($media))->each->delete();
    }

    /**
     * The membership that's still open (pending/active/suspended), if any -
     * there's at most one at a time, see MembershipForm.
     */
    public function currentMembership(): HasOne
    {
        return $this->hasOne(Membership::class)
            ->whereIn('status', array_map(fn (MembershipStatus $status) => $status->value, MembershipStatus::open()))
            ->latestOfMany();
    }

    /**
     * Roles (synced from the Keycloak groups "Vestide" and "Vestide/Manager",
     * see VestideAccountService) for the landlord's staff - they grant the
     * Vestide panel only. Managers can also manage the staff accounts.
     */
    public const VESTIDE_ROLE = 'Vestide';

    public const VESTIDE_MANAGER_ROLE = 'Vestide-Manager';

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'vestide') {
            return $this->hasRole([self::VESTIDE_ROLE, self::VESTIDE_MANAGER_ROLE]) || $this->isSuperAdmin();
        }

        // Vestide staff stay in their own panel. Everyone else keeps the
        // existing behaviour: in, with Shield permissions deciding what
        // they actually see.
        // TODO: Implement canAccessPanel() method for the admin panel.
        return ! $this->isVestideOnly();
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(config('filament-shield.super_admin.name'));
    }

    public function isVestideManager(): bool
    {
        return $this->hasRole(self::VESTIDE_MANAGER_ROLE) || $this->isSuperAdmin();
    }

    public function isVestideOnly(): bool
    {
        return $this->roles->isNotEmpty()
            && $this->roles->every(fn (Role $role) => in_array($role->name, [self::VESTIDE_ROLE, self::VESTIDE_MANAGER_ROLE], true));
    }

    /**
     * Overrides Spatie's HasPermissions::hasPermissionViaRole() - the
     * method every permission check ($user->can('Some:Permission')) runs
     * through via PermissionRegistrar::registerPermissions()'s Gate::before
     * hook - to exclude roles that are NDA-gated (they're some
     * BoardPosition's shield_role_id, and that position requires_nda) and
     * not yet satisfied by this user.
     *
     * Deliberately doesn't touch role *membership* - hasRole('Voorzitter')
     * still returns true regardless of NDA status, only checked here,
     * scoped to this one permission's candidate roles. A permission also
     * reachable via another, non-gated role is unaffected.
     */
    protected function hasPermissionViaRole(PermissionContract $permission): bool
    {
        if ($this instanceof RoleContract) {
            return false;
        }

        $suppressed = $this->ndaSuppressedRoleIds();

        $usableRoles = $permission->roles->reject(
            fn (Role $role) => isset($suppressed[$role->getKey()])
        );

        return $this->hasRole($usableRoles);
    }

    /**
     * Per user: the ids of the roles their NDAs currently block, as keys.
     * Worked out once (three queries) instead of on every permission check:
     * an admin page makes hundreds of checks, and doing this per check per
     * role cost thousands of queries and seconds per page.
     *
     * @var array<int, array<int, true>>
     */
    private static array $ndaSuppressedRoles = [];

    /**
     * Forgets what ndaSuppressedRoleIds() worked out, so the next permission
     * check reads the NDA state fresh. Called whenever a position, an
     * assignment or a signature changes (their models' booted()), and by a
     * queue worker before each job, so a change still counts at once, also
     * against an already-loaded User in the same process.
     */
    public static function forgetNdaState(): void
    {
        self::$ndaSuppressedRoles = [];
    }

    /**
     * @return array<int, true>
     */
    private function ndaSuppressedRoleIds(): array
    {
        return self::$ndaSuppressedRoles[$this->getKey()] ??= $this->computeNdaSuppressedRoleIds();
    }

    /**
     * Several positions can grant one role (global board positions usually
     * share the board role), and only some may need an NDA. What counts is
     * the positions this user actually holds: one of them with its NDA
     * cleared (or not needing one) is enough. A role given some other way
     * (by hand, not through a position) is blocked if an NDA position grants
     * it and none of those NDAs is signed by this user.
     *
     * @return array<int, true>
     */
    private function computeNdaSuppressedRoleIds(): array
    {
        $signed = BoardPositionSignature::query()
            ->where('user_id', $this->id)
            ->whereNotNull('signed_at')
            ->pluck('board_position_id')
            ->flip();

        $satisfied = fn (BoardPosition $position): bool => ! $position->requires_nda || $signed->has($position->id);

        $held = BoardPositionAssignment::query()
            ->where('user_id', $this->id)
            ->whereNull('ended_at')
            ->with('boardPosition')
            ->get()
            ->pluck('boardPosition')
            ->filter(fn (?BoardPosition $position) => $position?->shield_role_id !== null)
            ->groupBy('shield_role_id');

        $gating = BoardPosition::query()
            ->where('requires_nda', true)
            ->whereNotNull('shield_role_id')
            ->get()
            ->groupBy('shield_role_id');

        $suppressed = [];

        foreach ($held->keys()->merge($gating->keys())->unique() as $roleId) {
            $positions = $held->get($roleId) ?? $gating->get($roleId);

            if (! $positions->contains($satisfied)) {
                $suppressed[(int) $roleId] = true;
            }
        }

        return $suppressed;
    }

    /**
     * Keep Keycloak tokens and the remember token out of the audit trail -
     * they're secrets, not the kind of change history an audit log is for.
     * admin_ui and admin_locale are just display preferences (AdminUi,
     * AdminLocale), not worth an entry.
     *
     * Note: can't call parent::auditExcept() here - Auditable is a trait,
     * not a parent class, so `parent::` falls through to Eloquent's magic
     * __call() and throws a BadMethodCallException. Repeat 'updated_at'
     * (the trait's own default) explicitly instead.
     */
    protected function auditExcept(): array
    {
        return ['updated_at', 'remember_token', 'keycloak_token', 'keycloak_refresh_token', 'pass_secret', 'calendar_token', 'calendar_token_hash', 'phone', 'phone_hash', 'birth_date', 'access_tag_hash', 'postal_address', 'admin_ui', 'admin_locale'];
    }
}
