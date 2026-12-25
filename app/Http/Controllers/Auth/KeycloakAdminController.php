<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Keycloak\KeycloakAdminService;
use Exception;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Spatie\Permission\Models\Role;
use Throwable;

class KeycloakAdminController extends Controller
{
    private const RETRIED_SESSION_KEY = 'keycloak_login_retried';

    private const REAUTH_SESSION_KEY = 'keycloak_2fa_reauth';

    public function redirect()
    {
        $driver = Socialite::driver('keycloak');

        // Asked for by callback() when the login came without a second
        // factor: prompt=login makes Keycloak run the whole flow again
        // instead of reusing an SSO session that was opened with just a
        // password (for example in the app, before going to the admin).
        if (session()->get(self::REAUTH_SESSION_KEY)) {
            $driver->with(['prompt' => 'login']);
        }

        return $driver->redirect();
    }

    public function callback()
    {
        try {
            $keycloakUser = Socialite::driver('keycloak')->user();
        } catch (Exception $e) {
            activity('auth')
                ->event('login_failed')
                ->withProperties(['ip' => request()->ip()])
                ->log('Keycloak authentication failed');

            // There's no Filament login page (filament.admin.auth.login
            // doesn't exist): the panel logs in through Keycloak only. Most
            // failures are a stale state - the back button, an old tab, a
            // login link opened twice - and starting over fixes them. Only
            // once, though: a second failure in a row would otherwise
            // bounce between here and Keycloak forever.
            if (session()->pull(self::RETRIED_SESSION_KEY)) {
                abort(401, 'Logging in with Keycloak failed. Close this tab and try again.');
            }

            session()->put(self::RETRIED_SESSION_KEY, true);

            return redirect()->route('filament.admin.oauth.keycloak.redirect');
        }

        session()->forget(self::RETRIED_SESSION_KEY);

        if (config('services.keycloak.require_2fa') && ! $this->usedSecondFactor($keycloakUser)) {
            activity('auth')
                ->event('login_failed')
                // amr shows what Keycloak did send, for when setting this up.
                ->withProperties(['ip' => request()->ip(), 'reason' => 'no_second_factor', 'amr' => $this->authMethods($keycloakUser)])
                ->log('Keycloak login without two-factor authentication');

            // One forced re-login, then stop: if Keycloak still doesn't ask
            // for a code, the flow isn't set up for this account and
            // sending them round again won't change that.
            if (session()->pull(self::REAUTH_SESSION_KEY)) {
                abort(403, 'The admin requires two-factor authentication, but your account doesn\'t have it set up. Ask the board to turn it on for you.');
            }

            session()->put(self::REAUTH_SESSION_KEY, true);

            return redirect()->route('filament.admin.oauth.keycloak.redirect');
        }

        session()->forget(self::REAUTH_SESSION_KEY);

        $user = User::firstOrCreate(
            ['keycloak_id' => $keycloakUser->getId()],
            [
                'name' => $keycloakUser->getName(),
                'email' => $keycloakUser->getEmail(),
            ]
        );

        $keycloakRoles = $keycloakUser->getRaw()['groups'] ?? [];

        if (! (empty($keycloakRoles))) {
            $cleanedRoles = [];
            foreach ($keycloakRoles as $groupPath) {
                $roleName = trim(str_replace('/', '-', $groupPath), '-');

                if (! Role::query()->where('name', $roleName)->where('guard_name', 'web')->exists()) {
                    $this->createRoleForGroup($roleName, $groupPath);
                }

                $cleanedRoles[] = $roleName;
            }
            $user->syncRoles($cleanedRoles);
        } else {
            $user->syncRoles([]);
        }

        Filament::auth()->login($user);

        if ($user->isVestideOnly()) {
            return redirect()->to(Filament::getPanel('vestide')->getUrl());
        }

        return redirect()->intended('/');
    }

    /**
     * Whether Keycloak says this login included a second factor, read from
     * the "amr" claim (Authentication Method Reference). Keycloak only sends
     * it with an AMR mapper on the client and a reference on the OTP Form
     * execution - see keycloak-theme/README.md. Read from the access token
     * as well as userinfo, so it works whichever the mapper is added to.
     * The access token comes straight from Keycloak's token endpoint with
     * the client secret, not through the browser, so decoding it without
     * checking the signature is fine here.
     */
    private function usedSecondFactor(SocialiteUser $keycloakUser): bool
    {
        return array_intersect($this->authMethods($keycloakUser), config('services.keycloak.second_factor_amr')) !== [];
    }

    /** @return list<string> */
    private function authMethods(SocialiteUser $keycloakUser): array
    {
        $methods = (array) ($keycloakUser->getRaw()['amr'] ?? []);

        $parts = explode('.', (string) ($keycloakUser->token ?? ''));
        if (count($parts) === 3) {
            $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
            $methods = array_merge($methods, (array) ($claims['amr'] ?? []));
        }

        return array_values(array_unique(array_map('strval', $methods)));
    }

    /**
     * A role for a group the user is already in. Created quietly and linked
     * to that group: RoleObserver would provision a group named after the
     * flat role name instead, so a nested group like /Vestide/Manager would
     * get a stray top-level "Vestide-Manager" twin. Best-effort - without the
     * link the role still works, it just isn't synced back to Keycloak when
     * assigned from the admin.
     */
    private function createRoleForGroup(string $roleName, string $groupPath): void
    {
        $role = Role::withoutEvents(fn () => Role::create(['name' => $roleName, 'guard_name' => 'web']));

        try {
            $role->keycloak_group_id = app(KeycloakAdminService::class)->findOrCreateGroupPath($groupPath)['id'];
            $role->saveQuietly();
        } catch (Throwable $e) {
            Log::warning('Could not link new role to its Keycloak group', ['role' => $roleName, 'error' => $e->getMessage()]);
        }
    }
}
