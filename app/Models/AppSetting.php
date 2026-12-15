<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * A switch the board flips in the admin. Read through get()/set() so the
 * value is cached, a missing row falls back to its default, and every
 * change lands in the activity log.
 */
class AppSetting extends Model
{
    /**
     * Whether residents (and former residents, as beneficiaries) can apply
     * for membership from the app. Off doesn't affect a pending membership
     * the board created.
     */
    public const MEMBERSHIP_APPLICATIONS_OPEN = 'membership_applications_open';

    /**
     * Whether reserving needs a phone number verified over WhatsApp, on top
     * of a real-looking one. Off until WhatsApp is set up and residents had
     * the chance to verify.
     */
    public const PHONE_VERIFICATION_REQUIRED = 'phone_verification_required';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'json'];

    public static function get(string $key, mixed $default = null): mixed
    {
        $stored = Cache::rememberForever("app_setting:{$key}", fn () => ['value' => self::find($key)?->value]);

        return $stored['value'] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $old = self::get($key);

        self::updateOrCreate(['key' => $key], ['value' => $value]);

        // Logged by hand: activity_log's subject_id is numeric, and this
        // table is keyed by name, so the Auditable trait can't be used.
        activity()
            ->causedBy(auth()->user())
            ->withProperties(['key' => $key, 'old' => $old, 'new' => $value])
            ->event('updated')
            ->log("Setting {$key} changed");

        Cache::forget("app_setting:{$key}");
    }

    public static function membershipApplicationsOpen(): bool
    {
        return (bool) self::get(self::MEMBERSHIP_APPLICATIONS_OPEN, true);
    }

    public static function phoneVerificationRequired(): bool
    {
        return (bool) self::get(self::PHONE_VERIFICATION_REQUIRED, false);
    }
}
