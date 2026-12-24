<?php

namespace App\Filament\Resources\GeneralMeetings\RelationManagers;

use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAdvanceVote;
use App\Models\User;
use App\Services\GeneralMeetingService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Votes sent in advance by mail (statutes art. 15.6), once the board opened
 * that for the meeting. The board records each mail as it comes in, with
 * the mail itself attached; the votes in it count as cast at the meeting,
 * also if the member turns up after all.
 * The votes per item stay in the mail - this only keeps track of whose
 * votes count, so none are counted twice.
 */
class AdvanceVotesRelationManager extends RelationManager
{
    protected static string $relationship = 'advanceVotes';

    protected static ?string $title = 'Votes in advance';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof GeneralMeeting
            && ($ownerRecord->advance_voting_open || $ownerRecord->advanceVotes()->exists());
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('user_id')
                ->label('Member')
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => GeneralMeetingResource::memberOptions($search, votingOnly: true))
                ->getOptionLabelUsing(fn ($value) => ($user = User::find($value)) ? GeneralMeetingResource::memberLabel($user) : null)
                ->required()
                ->rule(fn (Get $get, ?GeneralMeetingAdvanceVote $record) => function (string $attribute, $value, Closure $fail) use ($get, $record) {
                    $user = User::find($value);
                    $receivedAt = $get('received_at') ? Carbon::parse($get('received_at')) : null;

                    if ($user && $receivedAt && ($problem = app(GeneralMeetingService::class)->advanceVoteProblem($this->getOwnerRecord(), $user, $receivedAt, $record))) {
                        $fail($problem);
                    }
                }),
            DateTimePicker::make('received_at')
                ->label('Mail received at')
                ->seconds(false)
                ->default(now())
                ->required(),
            ProxiesRelationManager::documentUpload('The mail', 'Save the mail (.eml, or as PDF) so the votes in it can be counted and checked later.'),
        ]);
    }

    public function table(Table $table): Table
    {
        $present = fn () => $this->getOwnerRecord()->presentUserIds();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort('received_at')
            ->description(fn () => $this->getOwnerRecord()->advance_voting_email
                ? 'Sent to '.$this->getOwnerRecord()->advance_voting_email.'. Counted from '.$this->getOwnerRecord()->advanceVotingOpensAt()->format('j M Y').' until the meeting starts.'
                : null)
            ->columns([
                TextColumn::make('user.name')->label('Member')->searchable(),
                TextColumn::make('received_at')->label('Received')->dateTime('j M Y, H:i'),
                IconColumn::make('document_path')
                    ->label('Mail saved')
                    ->boolean()
                    ->state(fn (GeneralMeetingAdvanceVote $record) => $record->document_path !== null),
                IconColumn::make('present')
                    ->label('Also in the room')
                    ->boolean()
                    ->tooltip('Their mailed votes still stand (art. 15.6). Don\'t let them vote again on what the mail covers.')
                    ->state(fn (GeneralMeetingAdvanceVote $record) => in_array($record->user_id, $present(), true)),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Record votes received')
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()) && $this->getOwnerRecord()->advance_voting_open)
                    ->mutateFormDataUsing(fn (array $data) => [...$data, 'recorded_by' => auth()->id()]),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('Download')
                    ->icon(Heroicon::ArrowDownTray)
                    ->color('gray')
                    ->visible(fn (GeneralMeetingAdvanceVote $record) => $record->document_path !== null)
                    ->url(fn (GeneralMeetingAdvanceVote $record) => $record->documentUrl('document_path'), shouldOpenInNewTab: true),
                EditAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
                DeleteAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
            ]);
    }
}
