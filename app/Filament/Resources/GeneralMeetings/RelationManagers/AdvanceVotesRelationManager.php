<?php

namespace App\Filament\Resources\GeneralMeetings\RelationManagers;

use App\Enums\AgendaItemType;
use App\Enums\VoteChoice;
use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAdvanceChoice;
use App\Models\GeneralMeetingAdvanceVote;
use App\Models\GeneralMeetingAgendaItem;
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
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Votes in advance');
    }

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
                ->label(__('Member'))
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
                ->label(__('Mail received at'))
                ->seconds(false)
                ->default(now())
                ->required(),
            ProxiesRelationManager::documentUpload(__('The mail'), __('Save the mail (.eml, or as PDF) so the votes in it can be counted and checked later.')),
            Section::make(__('What they voted'))
                ->description(__('Per item, as in the mail. Leave an item empty if the mail says nothing about it: then they didn\'t vote on it. Once an item has been voted on at the meeting, its choice is locked.'))
                ->schema(fn () => $this->choiceFields())
                ->visible(fn () => $this->votedItems()->isNotEmpty())
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }

    /**
     * @return Collection<int, GeneralMeetingAgendaItem>
     */
    private function votedItems(): Collection
    {
        return $this->getOwnerRecord()->agendaItems()->with('candidates')->get()->filter(fn (GeneralMeetingAgendaItem $item) => $item->type->isVoted())->values();
    }

    /**
     * @return list<Select>
     */
    private function choiceFields(): array
    {
        return $this->votedItems()->map(fn (GeneralMeetingAgendaItem $item) => Select::make("choice_{$item->id}")
            ->label($item->title)
            ->options($item->type === AgendaItemType::ELECTION
                ? [...$item->candidates->mapWithKeys(fn ($candidate) => ["candidate:{$candidate->id}" => $candidate->name])->all(), VoteChoice::BLANK->value => VoteChoice::BLANK->getLabel()]
                : collect(VoteChoice::cases())->mapWithKeys(fn (VoteChoice $choice) => [$choice->value => $choice->getLabel()])->all())
            ->disabled(fn () => $item->ballots()->exists())
            ->dehydrated(fn () => ! $item->ballots()->exists()))->all();
    }

    /**
     * @return array<string, string>
     */
    private static function choicesOf(GeneralMeetingAdvanceVote $vote): array
    {
        return $vote->choices()->get()->mapWithKeys(fn (GeneralMeetingAdvanceChoice $choice) => [
            "choice_{$choice->agenda_item_id}" => $choice->candidate_id ? "candidate:{$choice->candidate_id}" : $choice->choice?->value,
        ])->all();
    }

    /**
     * Saves the per-item choices from the form; items already voted on
     * aren't in $data (their fields don't dehydrate) and stay as they were.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveVote(?GeneralMeetingAdvanceVote $vote, array $data): GeneralMeetingAdvanceVote
    {
        $choices = collect($data)->filter(fn ($value, string $key) => str_starts_with($key, 'choice_'));
        $attributes = collect($data)->reject(fn ($value, string $key) => str_starts_with($key, 'choice_'))->all();

        return DB::transaction(function () use ($vote, $choices, $attributes) {
            $vote ??= $this->getOwnerRecord()->advanceVotes()->create([...$attributes, 'recorded_by' => auth()->id()]);
            $vote->wasRecentlyCreated || $vote->update($attributes);
            $items = $this->votedItems()->keyBy('id');

            foreach ($choices as $key => $value) {
                $item = $items->get((int) substr($key, 7));

                if (! $item || $item->ballots()->exists()) {
                    continue;
                }

                if (blank($value)) {
                    $vote->choices()->where('agenda_item_id', $item->id)->delete();

                    continue;
                }

                $candidate = str_starts_with($value, 'candidate:') ? (int) substr($value, 10) : null;

                if ($candidate !== null && ! $item->candidates->contains('id', $candidate)) {
                    continue;
                }

                $vote->choices()->updateOrCreate(['agenda_item_id' => $item->id], [
                    'choice' => $candidate ? null : VoteChoice::from($value),
                    'candidate_id' => $candidate,
                ]);
            }

            return $vote;
        });
    }

    public function table(Table $table): Table
    {
        $present = fn () => $this->getOwnerRecord()->presentUserIds();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort('received_at')
            ->description(fn () => $this->getOwnerRecord()->advance_voting_email
                ? __('Sent to :email. Counted from :date until the meeting starts.', ['email' => $this->getOwnerRecord()->advance_voting_email, 'date' => $this->getOwnerRecord()->advanceVotingOpensAt()->translatedFormat('j M Y')])
                : null)
            ->columns([
                TextColumn::make('user.name')->label(__('Member'))->searchable(),
                TextColumn::make('received_at')->label(__('Received'))->dateTime('j M Y, H:i'),
                IconColumn::make('document_path')
                    ->label(__('Mail saved'))
                    ->boolean()
                    ->state(fn (GeneralMeetingAdvanceVote $record) => $record->document_path !== null),
                TextColumn::make('choices_count')
                    ->label(__('Items voted on'))
                    ->counts('choices'),
                IconColumn::make('present')
                    ->label(__('Also in the room'))
                    ->boolean()
                    ->tooltip(__('Their mailed votes still stand (art. 15.6). Don\'t let them vote again on what the mail covers.'))
                    ->state(fn (GeneralMeetingAdvanceVote $record) => in_array($record->user_id, $present(), true)),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('Record votes received'))
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()) && $this->getOwnerRecord()->advance_voting_open)
                    ->using(fn (array $data) => $this->saveVote(null, $data)),
            ])
            ->recordActions([
                Action::make('download')
                    ->label(__('Download'))
                    ->icon(Heroicon::ArrowDownTray)
                    ->color('gray')
                    ->visible(fn (GeneralMeetingAdvanceVote $record) => $record->document_path !== null)
                    ->url(fn (GeneralMeetingAdvanceVote $record) => $record->documentUrl('document_path'), shouldOpenInNewTab: true),
                EditAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->mutateRecordDataUsing(fn (array $data, GeneralMeetingAdvanceVote $record) => [...$data, ...self::choicesOf($record)])
                    ->using(fn (GeneralMeetingAdvanceVote $record, array $data) => $this->saveVote($record, $data)),
                DeleteAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
            ]);
    }
}
