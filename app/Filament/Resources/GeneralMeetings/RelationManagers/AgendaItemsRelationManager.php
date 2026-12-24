<?php

namespace App\Filament\Resources\GeneralMeetings\RelationManagers;

use App\Enums\AgendaItemType;
use App\Enums\BallotMethod;
use App\Enums\BallotOutcome;
use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeetingAgendaItem;
use App\Models\GeneralMeetingBallot;
use App\Models\GeneralMeetingCandidate;
use App\Models\User;
use App\Services\GeneralMeetingVotingService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * The agenda: set up beforehand (and published to members in the app),
 * then voted on at the meeting. A vote is opened on an item - freezing who
 * can vote - and the result recorded as numbers, per member for a roll
 * call, or by acclamation; GeneralMeetingVotingService adds the votes sent
 * by mail and decides by the statutes.
 */
class AgendaItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'agendaItems';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Agenda');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label(__('Title'))->required()->maxLength(160)->columnSpanFull(),
            Select::make('type')
                ->label(__('Type'))
                ->options(AgendaItemType::class)
                ->default(AgendaItemType::PROPOSAL)
                ->required()
                ->live(),
            Toggle::make('is_second_meeting')
                ->label(__('Second meeting on this proposal (art. 19.3)'))
                ->helperText(__('Then it can be decided with 2/3 of the votes, however many members are present.'))
                ->visible(fn (Get $get) => self::type($get)?->needsQualifiedMajority() ?? false),
            Textarea::make('description')->label(__('Description'))->rows(4)->columnSpanFull(),
            Repeater::make('candidates')->label(__('Candidates'))
                ->relationship()
                ->orderColumn('position')
                ->visible(fn (Get $get) => self::type($get) === AgendaItemType::ELECTION)
                ->schema([
                    Select::make('user_id')
                        ->label(__('Member'))
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search) => GeneralMeetingResource::memberOptions($search))
                        ->getOptionLabelUsing(fn ($value) => User::find($value)?->name)
                        ->live()
                        ->afterStateUpdated(fn ($state, Set $set) => $state ? $set('name', User::find($state)?->name) : null),
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(120),
                ])
                ->columns(2)
                ->addActionLabel(__('Add candidate'))
                ->columnSpanFull(),
            ProxiesRelationManager::documentUpload(__('Document'), __('The proposal, or for a statute change the full text of the change (art. 19.2: open to members at least 5 days before). Members see it in the app once the agenda is published.')),
        ]);
    }

    private static function type(Get $get): ?AgendaItemType
    {
        $type = $get('type');

        return $type instanceof AgendaItemType ? $type : AgendaItemType::tryFrom((string) $type);
    }

    public function table(Table $table): Table
    {
        $voting = app(GeneralMeetingVotingService::class);
        $canRun = fn () => auth()->user()->can('update', $this->getOwnerRecord());

        return $table
            ->reorderable('position')
            ->defaultSort('position')
            ->poll('10s')
            ->columns([
                TextColumn::make('position')->label('#')->state(fn ($record, $rowLoop) => $rowLoop->iteration),
                TextColumn::make('title')->label(__('Title'))->wrap()->description(fn (GeneralMeetingAgendaItem $record) => $record->type->getLabel()),
                IconColumn::make('document_path')
                    ->label(__('Doc'))
                    ->icon(Heroicon::PaperClip)
                    ->color('gray')
                    ->state(fn (GeneralMeetingAgendaItem $record) => $record->document_path !== null ?: null)
                    ->tooltip(fn (GeneralMeetingAgendaItem $record) => $record->document_name),
                TextColumn::make('result')
                    ->label(__('Vote'))
                    ->wrap()
                    ->placeholder('-')
                    ->badge()
                    ->color(fn (GeneralMeetingAgendaItem $record) => match ($record->lastBallot()?->outcome) {
                        BallotOutcome::ADOPTED, BallotOutcome::ELECTED => 'success',
                        BallotOutcome::REJECTED, BallotOutcome::NO_QUORUM => 'danger',
                        BallotOutcome::NEXT_ROUND, BallotOutcome::LOT_NEEDED => 'warning',
                        default => 'gray',
                    })
                    ->state(fn (GeneralMeetingAgendaItem $record) => ($ballot = $record->lastBallot()) ? $voting->summary($ballot) : null),
            ])
            ->headerActions([
                CreateAction::make()->label(__('Add item'))->authorize($canRun),
            ])
            ->recordActions([
                Action::make('openVote')
                    ->label(__('Open vote'))
                    ->icon(Heroicon::HandRaised)
                    ->color('primary')
                    ->visible(fn (GeneralMeetingAgendaItem $record) => $record->type->isVoted()
                        && ! $record->openBallot()
                        && ! in_array($record->lastBallot()?->outcome, [BallotOutcome::ELECTED, BallotOutcome::LOT_NEEDED], true))
                    ->authorize($canRun)
                    ->modalHeading(fn (GeneralMeetingAgendaItem $record) => $record->lastBallot() ? __('New vote: :title', ['title' => $record->title]) : __('Vote: :title', ['title' => $record->title]))
                    ->modalDescription(fn (GeneralMeetingAgendaItem $record) => self::openDescription($record))
                    ->schema([
                        Select::make('method')
                            ->label(__('How'))
                            ->options(fn () => collect(BallotMethod::cases())
                                ->reject(fn (BallotMethod $method) => $method === BallotMethod::ELECTRONIC && ! $this->getOwnerRecord()->electronic_voting_open)
                                ->mapWithKeys(fn (BallotMethod $method) => [$method->value => $method->getLabel()]))
                            ->default(fn (GeneralMeetingAgendaItem $record) => match (true) {
                                $this->getOwnerRecord()->electronic_voting_open => BallotMethod::ELECTRONIC->value,
                                $record->type === AgendaItemType::ELECTION => BallotMethod::PAPER->value,
                                default => BallotMethod::ORAL->value,
                            })
                            ->helperText(__('Art. 17.7: oral, unless the chair chooses ballot papers; in an election any voter may ask for them. In the app when the meeting opened that (art. 15.5).'))
                            ->live()
                            ->required(),
                        Toggle::make('secret')
                            ->label(__('Secret'))
                            ->helperText(__('Who voted is kept, what they voted isn\'t. Use it where you would use ballot papers: always for people (art. 17.7) when anyone asks.'))
                            ->default(fn (GeneralMeetingAgendaItem $record) => $record->type === AgendaItemType::ELECTION)
                            ->visible(fn (Get $get) => $get('method') === BallotMethod::ELECTRONIC->value || $get('method') === BallotMethod::ELECTRONIC),
                    ])
                    ->action(fn (GeneralMeetingAgendaItem $record, array $data) => self::attempt(function () use ($voting, $record, $data) {
                        $ballot = $voting->open($record, $data['method'] instanceof BallotMethod ? $data['method'] : BallotMethod::from($data['method']), auth()->user(), (bool) ($data['secret'] ?? false));
                        Notification::make()->title(__('Vote open: :count votes in the room or by mail', ['count' => $ballot->eligible_votes]))->success()->send();
                    })),
                Action::make('recordResult')
                    ->label(__('Record result'))
                    ->icon(Heroicon::CheckCircle)
                    ->color('success')
                    ->visible(fn (GeneralMeetingAgendaItem $record) => ($ballot = $record->openBallot()) && ! $ballot->method->hasSlots())
                    ->authorize($canRun)
                    ->modalHeading(fn (GeneralMeetingAgendaItem $record) => __('Result: :title', ['title' => $record->title]))
                    ->modalDescription(fn (GeneralMeetingAgendaItem $record) => self::resultDescription($voting, $record->openBallot()))
                    ->schema(fn (GeneralMeetingAgendaItem $record) => self::resultFields($record->openBallot()))
                    ->action(fn (GeneralMeetingAgendaItem $record, array $data) => self::attempt(function () use ($voting, $record, $data) {
                        $ballot = $record->openBallot();
                        $room = $ballot->candidate_ids === null
                            ? $data
                            : [...$data, 'candidates' => collect($ballot->candidate_ids)->mapWithKeys(fn (int $id) => [$id => (int) ($data["candidate_{$id}"] ?? 0)])->all()];
                        $voting->record($ballot, $room, auth()->user());
                        Notification::make()->title($voting->summary($ballot->fresh()))->success()->send();
                    })),
                Action::make('recordRollCall')
                    ->label(__('Record roll call'))
                    ->icon(Heroicon::ClipboardDocumentList)
                    ->color('success')
                    ->visible(fn (GeneralMeetingAgendaItem $record) => $record->openBallot()?->method === BallotMethod::ROLL_CALL)
                    ->authorize($canRun)
                    ->modalHeading(fn (GeneralMeetingAgendaItem $record) => __('Roll call: :title', ['title' => $record->title]))
                    ->modalDescription(fn (GeneralMeetingAgendaItem $record) => self::resultDescription($voting, $record->openBallot()).' '.__('Leave someone empty if they didn\'t vote.'))
                    ->schema(fn (GeneralMeetingAgendaItem $record) => self::rollCallFields($voting, $record->openBallot()))
                    ->action(fn (GeneralMeetingAgendaItem $record, array $data) => self::attempt(function () use ($voting, $record, $data) {
                        $ballot = $record->openBallot();
                        $votes = collect($voting->rollCallSlots($ballot))
                            ->mapWithKeys(fn (array $slot) => [$slot['key'] => $data[self::slotField($slot['key'])] ?? null])
                            ->all();
                        $voting->recordRollCall($ballot, $votes, auth()->user());
                        Notification::make()->title($voting->summary($ballot->fresh()))->success()->send();
                    })),
                Action::make('closeAppVote')
                    ->label(__('Close vote'))
                    ->icon(Heroicon::LockClosed)
                    ->color('success')
                    ->visible(fn (GeneralMeetingAgendaItem $record) => $record->openBallot()?->method === BallotMethod::ELECTRONIC)
                    ->authorize($canRun)
                    ->modalHeading(fn (GeneralMeetingAgendaItem $record) => __('Close the vote: :title', ['title' => $record->title]))
                    ->modalDescription(function (GeneralMeetingAgendaItem $record) use ($voting) {
                        $ballot = $record->openBallot();
                        $in = $ballot->participations()->count();
                        $of = count($ballot->slots ?? []);

                        return __(":count of :total votes are in the app. Below only the paper votes of those who couldn't use it - not of anyone who voted in the app.", ['count' => $in, 'total' => $of]).' '.self::resultDescription($voting, $ballot);
                    })
                    ->schema(fn (GeneralMeetingAgendaItem $record) => [
                        Section::make(__('On paper'))->collapsed()->schema(self::resultFields($record->openBallot())),
                    ])
                    ->action(fn (GeneralMeetingAgendaItem $record, array $data) => self::attempt(function () use ($voting, $record, $data) {
                        $ballot = $record->openBallot();
                        $paper = $ballot->candidate_ids === null
                            ? $data
                            : [...$data, 'candidates' => collect($ballot->candidate_ids)->mapWithKeys(fn (int $id) => [$id => (int) ($data["candidate_{$id}"] ?? 0)])->all()];
                        $voting->closeElectronic($ballot, $paper, auth()->user());
                        Notification::make()->title($voting->summary($ballot->fresh()))->success()->send();
                    })),
                Action::make('drawLot')
                    ->label(__('Record lot'))
                    ->icon(Heroicon::Sparkles)
                    ->color('warning')
                    ->visible(fn (GeneralMeetingAgendaItem $record) => $record->lastBallot()?->outcome === BallotOutcome::LOT_NEEDED)
                    ->authorize($canRun)
                    ->modalDescription(fn (GeneralMeetingAgendaItem $record) => $voting->lot($record->lastBallot())[0] === 'elect'
                        ? __('The last two have as many votes: lot decides who is elected (art. 17.5).')
                        : __('Several have the fewest votes: lot decides who of them drops out (art. 17.5).'))
                    ->schema(fn (GeneralMeetingAgendaItem $record) => [
                        Select::make('candidate_id')
                            ->label(fn () => $voting->lot($record->lastBallot())[0] === 'elect' ? __('Elected by lot') : __('Drops out by lot'))
                            ->options(GeneralMeetingCandidate::query()->whereKey($voting->lot($record->lastBallot())[1])->pluck('name', 'id'))
                            ->required(),
                    ])
                    ->action(fn (GeneralMeetingAgendaItem $record, array $data) => self::attempt(fn () => $voting->recordLot($record->lastBallot(), GeneralMeetingCandidate::findOrFail($data['candidate_id'])))),
                Action::make('history')
                    ->label(__('All votes'))
                    ->icon(Heroicon::ListBullet)
                    ->color('gray')
                    ->visible(fn (GeneralMeetingAgendaItem $record) => $record->ballots()->count() > 1)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->modalContent(fn (GeneralMeetingAgendaItem $record) => new HtmlString('<ol style="list-style:decimal;padding-left:1.25rem">'.$record->ballots->map(fn (GeneralMeetingBallot $ballot) => '<li>'.e($ballot->method->getLabel().' · '.$voting->summary($ballot)).'</li>')->join('').'</ol>')),
                ActionGroup::make([
                    EditAction::make()->authorize($canRun),
                    DeleteAction::make()
                        ->authorize($canRun)
                        ->visible(fn (GeneralMeetingAgendaItem $record) => ! $record->ballots()->exists()),
                ]),
            ]);
    }

    private static function openDescription(GeneralMeetingAgendaItem $record): string
    {
        $tally = $record->generalMeeting->tally();
        $text = __('Who can vote is frozen now: :votes votes (:voters in the room, :proxies by proxy, :mail by mail).', ['votes' => $tally['votes'], 'voters' => $tally['voters'], 'proxies' => $tally['proxy_votes'], 'mail' => $tally['advance_votes']]);

        if ($record->type->needsQualifiedMajority()) {
            $text .= $record->is_second_meeting
                ? __(' Second meeting: 2/3 of the votes cast decides, however many are present.')
                : __(' Needs 2/3 of the votes cast, with 2/3 of the members present or represented.');
        }

        return $text;
    }

    private static function resultDescription(GeneralMeetingVotingService $voting, GeneralMeetingBallot $ballot): string
    {
        $mail = $voting->totals($ballot)['mail'];
        $mailLine = $ballot->candidate_ids === null
            ? __(':for for, :against against, :blank blank', ['for' => $mail['for'], 'against' => $mail['against'], 'blank' => $mail['blank']])
            : trans_choice(':count vote|:count votes', $mail['voters']);

        return __('Only the votes in the room: the :votes by mail are added automatically.', ['votes' => $mailLine]);
    }

    /**
     * @return list<mixed>
     */
    private static function resultFields(GeneralMeetingBallot $ballot): array
    {
        if ($ballot->method === BallotMethod::ACCLAMATION) {
            return [];
        }

        $number = fn (string $name, string $label) => TextInput::make($name)->label($label)->integer()->minValue(0)->default(0)->required();

        if ($ballot->candidate_ids === null) {
            return [Grid::make(4)->schema([
                $number('for', __('For')),
                $number('against', __('Against')),
                $number('blank', __('Blank')),
                $number('invalid', __('Invalid')),
            ])];
        }

        $names = GeneralMeetingCandidate::query()->whereKey($ballot->candidate_ids)->pluck('name', 'id');

        return [Grid::make(2)->schema([
            ...collect($ballot->candidate_ids)->map(fn (int $id) => $number("candidate_{$id}", $names[$id] ?? '?'))->all(),
            $number('blank', __('Blank')),
            $number('invalid', __('Invalid')),
        ])];
    }

    /**
     * @return list<mixed>
     */
    private static function rollCallFields(GeneralMeetingVotingService $voting, GeneralMeetingBallot $ballot): array
    {
        $options = $voting->options($ballot);

        return [Grid::make(2)->schema(collect($voting->rollCallSlots($ballot))
            ->map(fn (array $slot) => Select::make(self::slotField($slot['key']))->label($slot['label'])->options($options))
            ->all())];
    }

    private static function slotField(string $key): string
    {
        return 'slot_'.str_replace(':', '_', $key);
    }

    private static function attempt(callable $callback): void
    {
        try {
            $callback();
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }
}
