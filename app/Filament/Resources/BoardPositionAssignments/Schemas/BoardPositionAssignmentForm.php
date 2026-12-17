<?php

namespace App\Filament\Resources\BoardPositionAssignments\Schemas;

use App\Models\BoardPosition;
use App\Models\BoardPositionAssignment;
use App\Models\Organisation;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;

class BoardPositionAssignmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('user_id')
                    ->label('User')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    // Part of the (user_id, board_position_id) pair a given
                    // active row is unique on - changing either after
                    // creation would just orphan the record instead of
                    // "moving" an assignment, so both are create-only.
                    ->disabledOn('edit'),
                ...self::positionComponents(),
            ]);
    }

    /**
     * The commission picker's value for positions without a commission.
     */
    public const GENERAL_BOARD = 'general';

    /**
     * General board first, then every organisation that has positions.
     *
     * @return array<string|int, string>
     */
    public static function commissionOptions(): array
    {
        // A union, not a spread: spreading would renumber the ids.
        return [self::GENERAL_BOARD => 'General board']
            + Organisation::query()
                ->whereHas('boardPositions')
                ->orderBy('name')
                ->pluck('name', 'id')
                ->all();
    }

    /**
     * Shared by this form and the Users relation manager (where the user is
     * fixed via the relationship and not itself a field) - the board
     * position pick plus is_public/sort_order/status, none of which depend
     * on how user_id was set. $userId lets the relation manager pass the
     * owner record's id directly instead of reading it via $get('user_id').
     *
     * @return array<int, Select|Toggle|TextInput|TextEntry|Actions>
     */
    public static function positionComponents(?int $userId = null): array
    {
        return [
            // Not stored: narrows the position list, since every commission
            // has its own "Voorzitter" and "Lid".
            Select::make('commission')
                ->label('Commission')
                ->options(fn (): array => self::commissionOptions())
                ->placeholder('Any - general board or commission')
                ->dehydrated(false)
                ->live()
                ->afterStateHydrated(function (Select $component, ?BoardPositionAssignment $record): void {
                    if ($record) {
                        $component->state($record->boardPosition?->organisation_id ?? self::GENERAL_BOARD);
                    }
                })
                ->afterStateUpdated(fn (Set $set) => $set('board_position_id', null))
                ->disabledOn('edit'),
            Select::make('board_position_id')
                ->label('Board position')
                ->relationship('boardPosition', 'name', fn ($query, Get $get) => $query
                    ->with('organisation')
                    ->when($get('commission') === self::GENERAL_BOARD, fn ($query) => $query->whereNull('organisation_id'))
                    ->when(filled($get('commission')) && $get('commission') !== self::GENERAL_BOARD, fn ($query) => $query->where('organisation_id', $get('commission')))
                    ->orderBy('organisation_id')
                    ->orderBy('sort_order'))
                ->getOptionLabelFromRecordUsing(fn (BoardPosition $record): string => $record->name.' · '.($record->organisation?->name ?? 'General board'))
                ->searchable()
                ->preload()
                ->required()
                ->disabledOn('edit')
                // A user can hold several different positions at once
                // (that's the whole point of this table existing
                // separately from Membership) - just not the same one
                // twice while it's still active.
                ->rule(function (Get $get, ?BoardPositionAssignment $record) use ($userId) {
                    return function (string $attribute, $value, Closure $fail) use ($get, $record, $userId) {
                        $resolvedUserId = $userId ?? $get('user_id');

                        if (! $resolvedUserId || ! $value) {
                            return;
                        }

                        $alreadyHeld = BoardPositionAssignment::query()
                            ->where('user_id', $resolvedUserId)
                            ->where('board_position_id', $value)
                            ->whereNull('ended_at')
                            ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                            ->exists();

                        if ($alreadyHeld) {
                            $fail('This member already actively holds this position.');
                        }
                    };
                }),
            Toggle::make('is_public')
                ->label('Show on public board page')
                ->default(true),
            TextInput::make('sort_order')
                ->label('Display order')
                ->numeric()
                ->default(0),
            // Status and end/reinstate only mean something once the
            // assignment exists - not while creating one.
            TextEntry::make('assignment_status')
                ->label('Status')
                ->hidden(fn (?BoardPositionAssignment $record): bool => $record === null)
                ->state(fn (?BoardPositionAssignment $record) => $record?->ended_at
                    ? '🔴 Ended on '.$record->ended_at->format('Y-m-d H:i')
                    : '🟢 Active'
                ),
            Actions::make([
                Action::make('end_assignment')
                    ->label('End Assignment')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->size(Size::Small)
                    ->requiresConfirmation()
                    ->modalDescription('The position\'s role (and its Keycloak group membership) is revoked immediately - reinstating later grants it again.')
                    ->hidden(fn (?BoardPositionAssignment $record) => $record?->ended_at !== null)
                    ->action(function (?BoardPositionAssignment $record) {
                        $record->update(['ended_at' => now()]);

                        Notification::make()
                            ->title('Assignment ended')
                            ->warning()
                            ->send();
                    }),
                Action::make('reinstate')
                    ->label('Reinstate')
                    ->icon('heroicon-m-check-circle')
                    ->color('success')
                    ->size(Size::Small)
                    ->hidden(fn (?BoardPositionAssignment $record) => $record?->ended_at === null)
                    ->action(function (?BoardPositionAssignment $record) {
                        $record->update(['ended_at' => null]);

                        Notification::make()
                            ->title('Assignment reinstated')
                            ->success()
                            ->send();
                    }),
            ])
                ->key('assignmentActions')
                ->hidden(fn (?BoardPositionAssignment $record): bool => $record === null)
                ->columnSpanFull(),
        ];
    }
}
