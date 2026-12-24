<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Haven pass: one per person, for current residents and for active
 * members (who may have moved out, as a beneficiary or erelid). It says
 * plainly which of the two someone is - LID or BEWONER - because that's what
 * the person at the door needs to know.
 *
 * Its QR code is "HAVEN2:<user id>:<code>", where the code is a TOTP from a
 * secret per user. The app computes it on the phone (so the pass works
 * offline), and a Google Wallet pass carries the same secret as a rotating
 * barcode. A screenshot stops working within a minute or two. Cards from
 * before the pass ("HAVEN1:<member number>:<code>") still scan: their
 * secret moved over with them.
 *
 * Checking always looks at the live situation, so a pass stops working the
 * moment someone moves out or a membership ends or is suspended.
 */
class MemberCardService
{
    public const PREFIX = 'HAVEN2';

    public const LEGACY_PREFIX = 'HAVEN1';

    public const PERIOD = 30;

    public const DIGITS = 8;

    /**
     * Steps either side of now that still count: a phone's clock is rarely
     * exact, and a wallet pass may refresh late.
     */
    public const WINDOW = 2;

    public function hasCard(?User $user): bool
    {
        return $user !== null && $this->kind($user) !== null;
    }

    /**
     * 'member' for an active member (whether or not they live here),
     * 'resident' for a resident who isn't one, null for neither.
     *
     * @return 'member'|'resident'|null
     */
    public function kind(User $user): ?string
    {
        if ($this->activeMembership($user)) {
            return 'member';
        }

        return $user->isCurrentResident() ? 'resident' : null;
    }

    public function activeMembership(User $user): ?Membership
    {
        $membership = $user->currentMembership()->with('memberType')->first();

        return $membership?->status === MembershipStatus::ACTIVE && $membership->member_number !== null ? $membership : null;
    }

    /**
     * The secret, created on first use. Raw bytes.
     */
    public function secretFor(User $user): string
    {
        if ($user->pass_secret === null) {
            $user->forceFill(['pass_secret' => base64_encode(Totp::generateSecret())])->saveQuietly();
        }

        return base64_decode($user->pass_secret);
    }

    /**
     * Issues a new secret, so codes from the old one (a lost phone, a shared
     * wallet pass) stop working.
     */
    public function resetSecret(User $user): void
    {
        $user->forceFill(['pass_secret' => base64_encode(Totp::generateSecret())])->saveQuietly();
    }

    public function pattern(User $user): string
    {
        return self::PREFIX.":{$user->getKey()}:{totp}";
    }

    public function payload(User $user, ?int $timestamp = null): string
    {
        $code = Totp::code($this->secretFor($user), $timestamp ?? time(), self::PERIOD, self::DIGITS);

        return str_replace('{totp}', $code, $this->pattern($user));
    }

    /**
     * What the app needs to show the pass and compute codes itself.
     *
     * @return array<string, mixed>
     */
    public function card(User $user): array
    {
        return [
            ...$this->holder($user),
            'code' => [
                'algorithm' => 'TOTP_SHA1',
                'secret' => bin2hex($this->secretFor($user)),
                'period' => self::PERIOD,
                'digits' => self::DIGITS,
                'pattern' => $this->pattern($user),
            ],
        ];
    }

    /**
     * Who the pass belongs to and what they are - shown on the pass and to
     * whoever scans it. Nothing more personal than that.
     *
     * @return array<string, mixed>
     */
    public function holder(User $user): array
    {
        $membership = $user->currentMembership()->with('memberType')->first();
        $active = $membership?->status === MembershipStatus::ACTIVE;

        return [
            'kind' => $this->kind($user),
            'name' => $user->name,
            'is_resident' => $user->isCurrentResident(),
            'is_member' => $active && $membership->member_number !== null,
            'member_number' => $membership?->member_number,
            'member_type' => $membership?->memberType?->name,
            'membership_status' => $membership?->status->value,
            'has_voting_rights' => $active && $membership->has_voting_rights,
            'is_beneficiary' => (bool) $membership?->memberType?->is_beneficiary,
            'is_honorary' => (bool) $membership?->memberType?->is_honorary,
            'member_since' => $active ? $membership->joined_at?->toDateString() : null,
        ];
    }

    /**
     * Resolves a scanned code to its holder, if the code is current.
     *
     * @return array{0: 'valid'|'invalid'|'expired', 1: User|null}
     */
    public function resolve(string $scanned, ?int $now = null): array
    {
        $now ??= time();
        $digits = self::DIGITS;

        if (preg_match('/^'.self::PREFIX.':(\d{1,10}):(\d{'.$digits.'})$/', trim($scanned), $matches)) {
            $user = User::find((int) $matches[1]);
        } elseif (preg_match('/^'.self::LEGACY_PREFIX.':(\d{1,9}):(\d{'.$digits.'})$/', trim($scanned), $matches)) {
            $user = Membership::query()->where('member_number', (int) $matches[1])->first()?->user;
        } else {
            return ['invalid', null];
        }

        if (! $user || $user->pass_secret === null) {
            return ['invalid', null];
        }

        if (! Totp::verify($this->secretFor($user), $matches[2], $now, self::PERIOD, self::DIGITS, self::WINDOW)) {
            return ['expired', $user];
        }

        return ['valid', $user];
    }

    /**
     * $viewer is whoever scans: the holder's photo comes along only if they
     * may see it (User::PHOTO_PERMISSION, the board).
     *
     * @return array{result: 'valid'|'invalid'|'expired'|'inactive', message: string, repeat: bool, member: array<string, mixed>|null}
     */
    public function check(string $scanned, ?int $now = null, ?User $viewer = null): array
    {
        $now ??= time();
        [$result, $user] = $this->resolve($scanned, $now);

        if ($result === 'invalid') {
            return $this->result('invalid', 'This is not a Haven pass.');
        }

        if ($result === 'expired') {
            return $this->result('expired', 'This code has expired. Ask them to show the pass live, not a screenshot.', $user, viewer: $viewer);
        }

        if (! $this->hasCard($user)) {
            return $this->result('inactive', 'Not a resident or active member anymore.', $user, viewer: $viewer);
        }

        // The same code twice within its lifetime: fine at two doors, odd at one.
        $repeat = ! Cache::add('member-card-scan:'.hash('sha256', trim($scanned)), true, self::PERIOD * (2 * self::WINDOW + 1));

        return $this->result('valid', $this->kind($user) === 'member' ? 'Valid pass: member.' : 'Valid pass: resident.', $user, $repeat, $viewer);
    }

    /**
     * Gives a membership becoming active its member number. Numbers are never
     * reused, also not after the membership ends.
     */
    public function assignNumber(Membership $membership): void
    {
        if ($membership->member_number !== null || $membership->status !== MembershipStatus::ACTIVE) {
            return;
        }

        // One statement, so two approvals at once can't both read the same
        // maximum without one of them hitting the unique index - then retry.
        retry(3, fn () => DB::update(
            'update memberships set member_number = (select coalesce(max(member_number), 0) + 1 from memberships) where id = ? and member_number is null',
            [$membership->getKey()],
        ), 50, fn ($e) => $e instanceof UniqueConstraintViolationException);

        $membership->member_number = Membership::query()->whereKey($membership->getKey())->value('member_number');
        $membership->syncOriginalAttribute('member_number');
    }

    /**
     * `member` is the holder (kept under that name for app versions that
     * predate the pass). Its `photo_url` is null unless $viewer may see it.
     *
     * @return array{result: string, message: string, repeat: bool, member: array<string, mixed>|null}
     */
    private function result(string $result, string $message, ?User $user = null, bool $repeat = false, ?User $viewer = null): array
    {
        return [
            'result' => $result,
            'message' => $message,
            'repeat' => $repeat,
            'member' => $user ? [...$this->holder($user), 'photo_url' => $user->photoUrlFor($viewer)] : null,
        ];
    }
}
