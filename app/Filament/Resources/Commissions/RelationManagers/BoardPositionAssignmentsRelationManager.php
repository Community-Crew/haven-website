<?php

namespace App\Filament\Resources\Commissions\RelationManagers;

use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\User;
use App\Services\CommissionInviteService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Who holds this commission's positions, on the commission's own page -
 * and assigning someone to one of them without hunting through every
 * commission's "Voorzitter" in the general assignments list. Creating,
 * ending and reinstating go through BoardPositionAssignment as usual, so
 * BoardPositionAssignmentObserver still grants and revokes the roles.
 */
class BoardPositionAssignmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'boardPositionAssignments';

    protected static ?string $title = 'Board positions';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'boardPosition']))
            ->columns([
                TextColumn::make('user.name')
                    ->label('Member')
                    ->searchable(),
                TextColumn::make('boardPosition.name')
                    ->label('Position'),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->state(fn (BoardPositionAssignment $record): bool => $record->ended_at === null),
                IconColumn::make('is_public')
                    ->label('Public')
                    ->boolean(),
                TextColumn::make('ended_at')
                    ->label('Ended')
                    ->dateTime('d/m/Y')
                    ->placeholder('-'),
            ])
            ->defaultSort('ended_at')
            ->filters([
                TernaryFilter::make('active')
                    ->label('Active')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query) => $query->whereNull('board_position_assignments.ended_at'),
                        false: fn (Builder $query) => $query->whereNotNull('board_position_assignments.ended_at'),
                    ),
            ])
            ->headerActions([
                $this->inviteAction(),
                $this->assignAction(),
            ])
            ->recordActions([
                Action::make('end')
                    ->label('End')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->visible(fn (BoardPositionAssignment $record): bool => $record->ended_at === null && $this->canChange($record))
                    ->requiresConfirmation()
                    ->modalDescription('The position\'s role (and its Keycloak group membership) is revoked immediately - reinstating later grants it again.')
                    ->action(function (BoardPositionAssignment $record): void {
                        $record->update(['ended_at' => now()]);

                        Notification::make()->title('Assignment ended')->warning()->send();
                    }),
                Action::make('reinstate')
                    ->label('Reinstate')
                    ->icon('heroicon-m-check-circle')
                    ->color('success')
                    ->visible(fn (BoardPositionAssignment $record): bool => $record->ended_at !== null && $this->canChange($record))
                    ->action(function (BoardPositionAssignment $record): void {
                        $record->update(['ended_at' => null]);

                        Notification::make()->title('Assignment reinstated')->success()->send();
                    }),
            ]);
    }

    protected function assignAction(): Action
    {
        return Action::make('assign')
            ->label('Assign someone')
            ->icon('heroicon-m-user-plus')
            ->visible(fn (): bool => (bool) Auth::user()?->can('create', BoardPositionAssignment::class))
            ->modalHeading(fn (): string => 'Assign someone to '.$this->getOwnerRecord()->name)
            ->schema([
                Select::make('user_id')
                    ->label('Member')
                    ->options(fn (): array => User::query()->whereNull('anonymized_at')->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
                Select::make('board_position_id')
                    ->label('Position')
                    ->options(fn (): array => BoardPosition::query()
                        ->where('organisation_id', $this->getOwnerRecord()->getKey())
                        ->orderBy('sort_order')
                        ->pluck('name', 'id')
                        ->all())
                    ->helperText(fn (): ?string => $this->getOwnerRecord()->boardPositions()->exists()
                        ? null
                        : 'This commission has no positions yet - add them under Board positions first.')
                    ->required()
                    ->rule(fn (Get $get) => function (string $attribute, $value, Closure $fail) use ($get): void {
                        $alreadyHeld = BoardPositionAssignment::query()
                            ->where('user_id', $get('user_id'))
                            ->where('board_position_id', $value)
                            ->whereNull('ended_at')
                            ->exists();

                        if ($alreadyHeld) {
                            $fail('This member already actively holds this position.');
                        }
                    }),
                Toggle::make('is_public')
                    ->label('Show on public board page')
                    ->default(true),
                TextInput::make('sort_order')
                    ->label('Display order')
                    ->numeric()
                    ->default(0),
            ])
            ->action(function (array $data): void {
                // The position must belong to this commission - the options
                // already say so, this guards a tampered request.
                abort_unless(
                    BoardPosition::query()->whereKey($data['board_position_id'])->where('organisation_id', $this->getOwnerRecord()->getKey())->exists(),
                    403,
                );

                BoardPositionAssignment::create($data);

                Notification::make()->title('Assigned')->success()->send();
            });
    }

    /**
     * For someone without a Haven account yet - part of an external
     * committee's board, like café Meteor's. A resident or anyone already
     * known to Keycloak just gets the position.
     */
    protected function inviteAction(): Action
    {
        return Action::make('invite')
            ->label('Invite by email')
            ->icon('heroicon-m-envelope')
            ->color('gray')
            ->visible(fn (): bool => (bool) Auth::user()?->can('create', BoardPositionAssignment::class))
            ->modalHeading(fn (): string => 'Invite someone to '.$this->getOwnerRecord()->name)
            ->modalDescription('Someone without an account gets an email to set a password and can then log into the admin with what their position allows. Someone who already has an account (a resident) just gets the position.')
            ->modalSubmitActionLabel('Invite')
            ->schema([
                TextInput::make('email')
                    ->email()
                    ->required(),
                TextInput::make('first_name')
                    ->required(),
                TextInput::make('last_name')
                    ->required(),
                Select::make('board_position_id')
                    ->label('Position')
                    ->options(fn (): array => BoardPosition::query()
                        ->where('organisation_id', $this->getOwnerRecord()->getKey())
                        ->orderBy('sort_order')
                        ->pluck('name', 'id')
                        ->all())
                    ->helperText(fn (): ?string => $this->getOwnerRecord()->boardPositions()->exists()
                        ? null
                        : 'There are no positions yet - add them under Board positions first.')
                    ->required(),
            ])
            ->action(function (array $data): void {
                $position = BoardPosition::query()
                    ->whereKey($data['board_position_id'])
                    ->where('organisation_id', $this->getOwnerRecord()->getKey())
                    ->firstOrFail();

                try {
                    $result = app(CommissionInviteService::class)->invite($position, $data['email'], $data['first_name'], $data['last_name']);
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Inviting failed')
                        ->body('Keycloak could not create the account or send the email. Nothing was changed; check the logs and try again.')
                        ->danger()
                        ->send();

                    return;
                }

                $name = $result['user']->name;

                Notification::make()
                    ->title(match (true) {
                        ! $result['assigned'] => "{$name} already holds this position",
                        $result['invited'] => "Invitation sent to {$name}",
                        default => "{$name} already had an account and now holds the position",
                    })
                    ->body($result['invited'] ? 'The link in the email is valid for three days.' : null)
                    ->{$result['assigned'] ? 'success' : 'warning'}()
                    ->send();
            });
    }

    private function canChange(BoardPositionAssignment $record): bool
    {
        return (bool) Auth::user()?->can('update', $record);
    }
}
