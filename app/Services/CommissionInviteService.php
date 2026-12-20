<?php

namespace App\Services;

use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\User;
use App\Services\Keycloak\KeycloakAdminService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

/**
 * Puts someone on an organisation's board by email - also someone who
 * doesn't live at Haven, like part of café Meteor's board. Whoever already
 * has an account (a resident, or anyone known to Keycloak) just gets the
 * position; anyone else gets a Keycloak account and an email to set a
 * password. The position then grants its role as usual
 * (BoardPositionAssignmentObserver).
 */
class CommissionInviteService
{
    public function __construct(protected KeycloakAdminService $keycloak) {}

    /**
     * "invited": a new account was made and the setup email sent.
     * "assigned": false when they already held the position.
     *
     * @return array{user: User, invited: bool, assigned: bool}
     */
    public function invite(BoardPosition $position, string $email, string $firstName, string $lastName): array
    {
        $email = mb_strtolower(trim($email));
        $invited = false;

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if (! $user) {
            $keycloakId = $this->keycloak->findUserByEmail($email)['id'] ?? null;

            if (! $keycloakId) {
                $keycloakId = $this->keycloak->createUser($email, $firstName, $lastName);
                $this->keycloak->sendActionsEmail(
                    $keycloakId,
                    ['UPDATE_PASSWORD', 'VERIFY_EMAIL'],
                    Filament::getPanel('admin')->getUrl(),
                );
                $invited = true;
            }

            $user = User::query()->where('keycloak_id', $keycloakId)->first()
                ?? User::create([
                    'name' => trim("{$firstName} {$lastName}"),
                    'email' => $email,
                    'keycloak_id' => $keycloakId,
                ]);
        }

        $assigned = DB::transaction(function () use ($user, $position): bool {
            $holds = BoardPositionAssignment::query()
                ->where('user_id', $user->id)
                ->where('board_position_id', $position->id)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->exists();

            if ($holds) {
                return false;
            }

            BoardPositionAssignment::create([
                'user_id' => $user->id,
                'board_position_id' => $position->id,
                'is_public' => false,
            ]);

            return true;
        });

        return ['user' => $user, 'invited' => $invited, 'assigned' => $assigned];
    }
}
