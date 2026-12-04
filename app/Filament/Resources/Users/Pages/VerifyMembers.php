<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\MembershipStatus;
use App\Filament\Resources\Users\UserResource;
use App\Models\Membership;
use App\Models\MemberType;
use App\Services\MembershipReviewService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * The board's in-person check of new members, one application at a time -
 * the membership counterpart of Tiedr. The applicant stands at the table
 * with their ID: the page shows the name and birth date to compare, the
 * member type to pick, and a tag field so a key can be handed out in the
 * same go. Approve/Reject/Skip move straight on to the next application;
 * the side list lets you jump to whoever is actually standing there.
 *
 * @property-read Schema $form
 */
class VerifyMembers extends Page
{
    protected static string $resource = UserResource::class;

    protected string $view = 'filament.resources.users.pages.verify-members';

    protected static ?string $title = 'Verify members';

    #[Url(as: 'application')]
    public ?int $membershipId = null;

    /**
     * Skipped this session, kept out of the queue until the page reloads.
     *
     * @var array<int, int>
     */
    public array $skipped = [];

    public int $verifiedCount = 0;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    protected ?Membership $cachedMembership = null;

    public static function canAccess(array $parameters = []): bool
    {
        return (bool) Auth::user()?->can('Update:Membership');
    }

    public function mount(): void
    {
        $this->load();
    }

    public function getSubheading(): ?string
    {
        return 'Check their ID at the table, pick the member type and hand out a tag.';
    }

    public function getMembership(): ?Membership
    {
        return $this->cachedMembership ??= $this->membershipId
            ? Membership::query()->with(['user.unit', 'memberType', 'identityVerifiedBy'])->find($this->membershipId)
            : null;
    }

    /**
     * @return Collection<int, Membership>
     */
    public function getQueue(): Collection
    {
        return $this->service()->readyQuery()
            ->where('user_id', '!=', Auth::id())
            ->get();
    }

    /**
     * Pending, but still waiting on the applicant - here so the board can
     * tell someone at the table what they still have to do in the app.
     *
     * @return Collection<int, array{membership: Membership, missing: string}>
     */
    public function getIncomplete(): Collection
    {
        return Membership::query()
            ->where('status', MembershipStatus::PENDING)
            ->with('user')
            ->latest()
            ->get()
            ->reject(fn (Membership $membership) => $this->service()->isReady($membership))
            ->map(fn (Membership $membership) => [
                'membership' => $membership,
                'missing' => $this->missingFor($membership),
            ])
            ->values();
    }

    public function getAge(): ?int
    {
        $birthDate = $this->getMembership()?->user->birth_date;

        return $birthDate ? Carbon::parse($birthDate)->age : null;
    }

    public function canDecide(): bool
    {
        $membership = $this->getMembership();

        return $this->service()->isReady($membership) && $this->service()->canReview($membership, Auth::user());
    }

    public function pick(int $membershipId): void
    {
        $this->skipped = array_values(array_diff($this->skipped, [$membershipId]));
        $this->membershipId = $membershipId;
        $this->load();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Radio::make('member_type_id')
                    ->label('Member type')
                    ->options(fn () => $this->service()->typesFor($this->getMembership())->pluck('name', 'id'))
                    ->descriptions(fn () => $this->service()->typesFor($this->getMembership())->pluck('description', 'id')->filter())
                    ->required(),
                Checkbox::make('id_checked')
                    ->label('Name and birth date match their ID. I did not keep a copy.')
                    ->accepted()
                    ->validationMessages(['accepted' => 'Check their ID first.']),
                TextInput::make('access_tag')
                    ->label('Tag / key')
                    ->helperText(fn () => $this->getMembership()?->user->access_tag_hash
                        ? 'They already have one. Scanning a new one replaces it.'
                        : 'Optional: scan the tag or key you hand out.')
                    ->placeholder('Scan tag or key')
                    ->autocomplete(false)
                    ->rule(fn () => function (string $attribute, $value, Closure $fail) {
                        $user = $this->getMembership()?->user;

                        if ($user && filled($value) && $this->service()->accessTagTaken($value, $user)) {
                            $fail('This tag is already linked to someone else.');
                        }
                    }),
            ])
            ->statePath('data');
    }

    public function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-m-check-badge')
            ->color('success')
            ->size('lg')
            ->visible(fn (): bool => $this->canDecide())
            ->action(function (): void {
                $state = $this->form->getState();

                if (! $this->stillOpen()) {
                    return;
                }

                $membership = $this->getMembership();
                $type = $this->service()->typesFor($membership)->firstWhere('id', (int) $state['member_type_id']);

                if (! $type instanceof MemberType) {
                    Notification::make()->title('Pick a member type')->danger()->send();

                    return;
                }

                $this->service()->approve($membership, $type, Auth::user(), $state['access_tag'] ?? null);

                Notification::make()
                    ->title("Welcome, {$membership->user->name}")
                    ->body("Approved as {$type->name}. They get an email.")
                    ->success()
                    ->send();

                $this->advance(verified: true);
            });
    }

    public function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon('heroicon-m-x-mark')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => $this->canDecide())
            ->requiresConfirmation()
            ->modalHeading(fn () => 'Reject '.$this->getMembership()?->user->name.'?')
            ->modalDescription('Ends the pending membership and emails them. They can apply again later.')
            ->action(function (): void {
                if (! $this->stillOpen()) {
                    return;
                }

                $this->service()->reject($this->getMembership());

                Notification::make()->title('Application rejected')->success()->send();

                $this->advance();
            });
    }

    public function skipAction(): Action
    {
        return Action::make('skip')
            ->label('Later')
            ->icon('heroicon-m-forward')
            ->color('gray')
            ->visible(fn (): bool => $this->getMembership() !== null)
            ->action(function (): void {
                $this->skipped[] = $this->membershipId;
                $this->advance();
            });
    }

    /**
     * Two board members can work the queue at once: if someone else decided
     * since this was put on screen, say so and move on.
     */
    protected function stillOpen(): bool
    {
        $fresh = $this->getMembership()->fresh(['user', 'identityVerifiedBy']);

        if ($this->service()->isReady($fresh)) {
            return true;
        }

        Notification::make()
            ->title('Already handled')
            ->body($fresh->identityVerifiedBy
                ? "{$fresh->identityVerifiedBy->name} already approved this one."
                : 'This application changed in the meantime.')
            ->warning()
            ->send();

        $this->advance();

        return false;
    }

    protected function advance(bool $verified = false): void
    {
        if ($verified) {
            $this->verifiedCount++;
        }

        $this->membershipId = null;
        $this->load();
    }

    protected function load(): void
    {
        $this->cachedMembership = null;
        $this->membershipId ??= $this->service()->readyQuery()
            ->where('user_id', '!=', Auth::id())
            ->whereNotIn('id', $this->skipped)
            ->value('id');

        $membership = $this->getMembership();
        $types = $this->service()->typesFor($membership);

        $this->form->fill([
            // Keep a type the board set up front, else the obvious one.
            'member_type_id' => $types->firstWhere('id', $membership?->member_type_id)?->id
                ?? ($types->count() === 1 ? $types->first()->id : null),
            'id_checked' => false,
            'access_tag' => null,
        ]);
    }

    private function missingFor(Membership $membership): string
    {
        $user = $membership->user;

        return collect([
            blank($user->phone) ? 'phone number' : null,
            blank($user->birth_date) ? 'birth date' : null,
            $user->moved_out_at && blank($user->postal_address) ? 'postal address' : null,
            $membership->documents_accepted_at === null ? 'accept statutes & house rules' : null,
        ])->filter()->implode(', ') ?: 'nothing';
    }

    private function service(): MembershipReviewService
    {
        return app(MembershipReviewService::class);
    }
}
