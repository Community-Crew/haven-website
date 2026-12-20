<?php

namespace App\Filament\Resources\AgendaItems\Schemas;

use App\Enums\RegistrationAudience;
use App\Filament\Support\MediaCoverPicker;
use App\Filament\Support\MediaRichEditor;
use App\Models\Agenda;
use App\Models\AgendaItem;
use App\Models\Organisation;
use App\Models\QuestionTemplate;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AgendaItemForm
{
    public const COVER_STATE_KEY = 'cover_image';

    public const COVER_COLLECTION = 'agenda-items-cover';

    /**
     * Sign-up questions, as asked on an activity and kept in a template.
     */
    public static function questionsRepeater(string $name): Repeater
    {
        return Repeater::make($name)
            ->label('Questions')
            ->addActionLabel('Add question')
            ->reorderable()
            ->collapsible()
            ->itemLabel(fn (array $state) => $state['label'] ?? null)
            ->columns(2)
            ->columnSpanFull()
            ->schema([
                // Answers are stored under this, so it never changes.
                Hidden::make('id')
                    ->default(fn () => Str::lower(Str::random(8))),
                TextInput::make('label')
                    ->label('Question')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Select::make('type')
                    ->options([
                        'short' => 'Short answer',
                        'long' => 'Long answer',
                        'choice' => 'Choice from options',
                        'boolean' => 'Yes/no (tick box)',
                    ])
                    ->default('short')
                    ->required()
                    ->live(),
                Toggle::make('required')
                    ->helperText(fn (Get $get) => $get('type') === 'boolean' ? 'Required: it must be ticked to sign up.' : null)
                    ->inline(false),
                Toggle::make('show_at_check_in')
                    ->label('Show at check-in')
                    ->helperText('Shown to whoever scans the pass at the door, like a diet or an allergy.')
                    ->default(true)
                    ->inline(false),
                TagsInput::make('options')
                    ->placeholder('Type an option and press Enter')
                    ->required()
                    ->visible(fn (Get $get) => $get('type') === 'choice')
                    ->columnSpanFull(),
            ]);
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make('activity')
                    ->contained(false)
                    ->tabs([
                        Tab::make('Activity')
                            ->icon('heroicon-m-calendar')
                            ->columns(2)
                            ->schema(self::activityComponents()),
                        Tab::make('Repeat')
                            ->icon('heroicon-m-arrow-path')
                            ->columns(2)
                            ->visibleOn('create')
                            ->schema(self::repeatComponents()),
                        Tab::make('Sign-up')
                            ->icon('heroicon-m-user-group')
                            ->columns(2)
                            ->badge(fn (Get $get): ?string => $get('registration_enabled') ? 'On' : null)
                            ->schema(self::registrationComponents()),
                        Tab::make('Image')
                            ->icon('heroicon-m-photo')
                            ->schema([
                                Section::make()
                                    ->description('The cover image shown in the app.')
                                    ->schema(MediaCoverPicker::formComponents(self::COVER_STATE_KEY, self::COVER_COLLECTION)),
                            ]),
                    ]),
            ]);
    }

    /**
     * What's needed to put something in the agenda. Only the title and the
     * times are required; the rest defaults to the planner's organisation,
     * that organisation's usual agenda and the planner themselves.
     *
     * @return array<int, Component>
     */
    public static function activityComponents(): array
    {
        return [
            TextInput::make('title')
                ->required()
                ->maxLength(255)
                ->autofocus()
                ->columnSpanFull(),
            DateTimePicker::make('start_date')
                ->label('Starts')
                ->seconds(false)
                ->minutesStep(5)
                ->required()
                ->live(onBlur: true)
                ->afterStateUpdated(function (?string $state, ?string $old, Get $get, Set $set) {
                    if (! $state) {
                        return;
                    }

                    // Moving the start moves the end along, keeping the
                    // length; an empty or earlier end becomes two hours.
                    $start = Carbon::parse($state);
                    $end = $get('end_date') ? Carbon::parse($get('end_date')) : null;
                    $length = $old && $end && $end->gt(Carbon::parse($old))
                        ? (int) Carbon::parse($old)->diffInMinutes($end)
                        : 120;

                    if (! $end || $end->lte($start) || $old) {
                        $set('end_date', $start->copy()->addMinutes($length)->format('Y-m-d H:i:s'));
                    }
                }),
            DateTimePicker::make('end_date')
                ->label('Ends')
                ->seconds(false)
                ->minutesStep(5)
                ->required()
                ->after('start_date'),
            Select::make('organisation_id')
                ->label('Organisation')
                ->options(fn (): array => self::organisationOptions())
                ->default(fn (): ?int => count($options = self::organisationOptions()) === 1 ? array_key_first($options) : null)
                ->searchable()
                ->required()
                ->live()
                ->afterStateUpdated(function (?string $state, Get $get, Set $set) {
                    if ($state && ! $get('agenda_id')) {
                        $set('agenda_id', self::usualAgendaFor((int) $state));
                    }
                })
                // Guards a tampered request: the options already say so.
                ->in(fn (): array => array_keys(self::organisationOptions())),
            Select::make('agenda_id')
                ->label('Agenda')
                ->helperText('The category residents filter on in the app.')
                ->relationship('agenda', 'name', fn (Builder $query, ?AgendaItem $record) => self::agendaQuery($query, $record?->agenda_id))
                ->default(fn (): ?int => count($options = self::organisationOptions()) === 1 ? self::usualAgendaFor(array_key_first($options)) : null)
                // Guards a tampered request (or ?agenda= in the create URL).
                ->in(fn (?AgendaItem $record): array => self::agendaQuery(Agenda::query(), $record?->agenda_id)->pluck('id')->all())
                ->searchable()
                ->preload()
                ->createOptionForm(fn (): ?array => Auth::user()?->can('create', Agenda::class) ? [
                    TextInput::make('name')
                        ->required(),
                    Textarea::make('description')
                        ->required()
                        ->rows(4)
                        ->columnSpanFull(),
                    Toggle::make('public')
                        ->default(true)
                        ->required(),
                ] : null)
                ->required(),
            MediaRichEditor::make('description', 'agenda-items')
                ->columnSpanFull(),
            TextInput::make('short_description')
                ->label('Summary')
                ->helperText('One line for the agenda list. Left empty, the start of the description is used.')
                ->maxLength(255)
                ->columnSpanFull(),
            Select::make('user_id')
                ->label('Organiser')
                ->helperText('Can check people in at the door.')
                ->relationship('user', 'name', fn (Builder $query, ?AgendaItem $record) => self::organiserQuery($query, $record?->user_id))
                ->getOptionLabelFromRecordUsing(fn (User $record) => "{$record->name} ({$record->email})")
                ->searchable(['name', 'email'])
                ->default(fn (): ?int => Auth::id())
                ->required(),
            Radio::make('apply_to')
                ->label('Save changes to')
                ->options([
                    'this' => 'Only this date',
                    'following' => 'This and all following dates in the series',
                ])
                ->default('this')
                ->visible(fn (?AgendaItem $record, string $operation): bool => $operation === 'edit' && filled($record?->series_id))
                ->columnSpanFull(),
        ];
    }

    /**
     * @return array<int, Component>
     */
    public static function repeatComponents(): array
    {
        return [
            Toggle::make('repeat')
                ->label('Repeat this activity')
                ->helperText('Creates a linked series: each date can still be changed on its own, or together with the dates after it.')
                ->live()
                ->columnSpanFull(),
            Select::make('repeat_every')
                ->label('Every')
                ->options([
                    1 => 'Week',
                    2 => 'Two weeks',
                    4 => 'Four weeks',
                ])
                ->default(1)
                ->required(fn (Get $get): bool => (bool) $get('repeat'))
                ->visible(fn (Get $get): bool => (bool) $get('repeat'))
                ->live(),
            DatePicker::make('repeat_until')
                ->label('Until')
                ->required(fn (Get $get): bool => (bool) $get('repeat'))
                ->visible(fn (Get $get): bool => (bool) $get('repeat'))
                ->afterOrEqual('start_date')
                ->maxDate(now()->addYear())
                ->live()
                ->helperText(function (Get $get): ?string {
                    $dates = self::repeatDates($get('start_date'), $get('repeat_every'), $get('repeat_until'));

                    return $dates === [] ? null : count($dates).' dates in total, the last on '.end($dates)->translatedFormat('l j F Y').'.';
                }),
        ];
    }

    /**
     * @return array<int, Component>
     */
    public static function registrationComponents(): array
    {
        return [
            Toggle::make('registration_enabled')
                ->label('People sign up for this activity')
                ->helperText('When it is full, new sign-ups go on a waiting list and move up when a spot frees.')
                ->live()
                ->columnSpanFull(),
            Select::make('registration_audience')
                ->label('Who may sign up')
                ->options(RegistrationAudience::class)
                ->default(RegistrationAudience::RESIDENTS)
                ->required()
                ->visible(fn (Get $get) => $get('registration_enabled')),
            TextInput::make('capacity')
                ->label('Places')
                ->helperText('Leave empty for no limit.')
                ->numeric()
                ->integer()
                ->minValue(1)
                ->visible(fn (Get $get) => $get('registration_enabled')),
            DateTimePicker::make('registration_deadline')
                ->label('Sign-up deadline')
                ->helperText('Leave empty to keep it open until the activity starts.')
                ->seconds(false)
                ->beforeOrEqual('start_date')
                ->visible(fn (Get $get) => $get('registration_enabled')),
            Select::make('question_template')
                ->label('Add questions from a template')
                ->helperText('Adds a copy of the template\'s questions below; you can still change them for this activity.')
                ->options(fn () => QuestionTemplate::query()->orderBy('name')->pluck('name', 'id'))
                ->placeholder('Choose a template…')
                ->dehydrated(false)
                ->live()
                ->afterStateUpdated(function (?string $state, Get $get, Set $set) {
                    if (! $state || ! ($template = QuestionTemplate::find($state))) {
                        return;
                    }

                    $questions = $get('registration_questions') ?? [];
                    foreach ($template->copyOfQuestions() as $question) {
                        $questions[(string) Str::uuid()] = $question;
                    }

                    $set('registration_questions', $questions);
                    $set('question_template', null);
                })
                ->visible(fn (Get $get) => $get('registration_enabled'))
                ->columnSpanFull(),
            self::questionsRepeater('registration_questions')
                ->helperText('Asked when signing up. Answers are visible to the board and the organisers, and wiped 30 days after the activity. Changing a question later keeps the answers already given; removing it hides them.')
                ->visible(fn (Get $get) => $get('registration_enabled')),
        ];
    }

    /**
     * Takes the repeat and "save changes to" choices out of the form data,
     * which isn't a column of the activity.
     *
     * @return array{starts: list<Carbon>, following: bool}
     */
    public static function pullSeriesOptions(array &$data): array
    {
        $options = [
            'starts' => ($data['repeat'] ?? false)
                ? self::repeatDates($data['start_date'] ?? null, $data['repeat_every'] ?? null, $data['repeat_until'] ?? null)
                : [],
            'following' => ($data['apply_to'] ?? 'this') === 'following',
        ];

        unset($data['repeat'], $data['repeat_every'], $data['repeat_until'], $data['apply_to']);

        return $options;
    }

    /**
     * The organisations the current planner may pick: all of them with the
     * manage-all permission, otherwise their own.
     *
     * @return array<int, string>
     */
    public static function organisationOptions(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        return Organisation::query()
            ->when(! AgendaItem::managesAllOrganisations($user), fn (Builder $query) => $query->whereKey(AgendaItem::planningOrganisationIdsFor($user)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The organisation's own agenda, or else the agenda it put its latest
     * activity in - if the planner may use that one.
     */
    public static function usualAgendaFor(int $organisationId): ?int
    {
        $own = Agenda::query()->where('organisation_id', $organisationId)->orderBy('id')->value('id');

        if ($own !== null) {
            return $own;
        }

        $last = AgendaItem::withTrashed()
            ->where('organisation_id', $organisationId)
            ->latest('id')
            ->value('agenda_id');

        return $last !== null && self::agendaQuery(Agenda::query())->whereKey($last)->exists() ? $last : null;
    }

    /**
     * Every agenda for a full planner; otherwise only those of the
     * planner's own organisations (Agenda::scopeUsableBy).
     */
    protected static function agendaQuery(Builder $query, ?int $current = null): Builder
    {
        $user = Auth::user();

        return $user instanceof User ? $query->usableBy($user, $current) : $query->whereRaw('1 = 0');
    }

    /**
     * Anyone for a full planner; otherwise the people of the planner's own
     * organisations, so an external committee doesn't get to browse every
     * resident's name and email address.
     */
    protected static function organiserQuery(Builder $query, ?int $current = null): Builder
    {
        $user = Auth::user();
        $query->whereNull('anonymized_at');

        if (! $user instanceof User || AgendaItem::managesAllOrganisations($user)) {
            return $query;
        }

        $organisations = AgendaItem::planningOrganisationIdsFor($user);

        return $query->where(fn (Builder $query) => $query
            // The current organiser stays, even from outside: saving
            // shouldn't fail on someone a full planner picked.
            ->whereKey(array_filter([$user->getKey(), $current]))
            ->orWhereHas('organisations', fn (Builder $query) => $query->whereIn('organisations.id', $organisations))
            ->orWhereHas('boardPositionAssignments', fn (Builder $query) => $query
                ->whereNull('ended_at')
                ->whereHas('boardPosition', fn (Builder $query) => $query->whereIn('organisation_id', $organisations))));
    }

    /**
     * The start of every date in a repeating series, the first included.
     * At most a year ahead.
     *
     * @return list<Carbon>
     */
    public static function repeatDates(mixed $start, mixed $every, mixed $until): array
    {
        if (blank($start) || blank($every) || blank($until)) {
            return [];
        }

        try {
            $date = Carbon::parse($start);
            $last = Carbon::parse($until)->endOfDay();
        } catch (\Throwable) {
            return [];
        }

        $last = $last->min($date->copy()->addYear());
        $dates = [];

        while ($date->lte($last)) {
            $dates[] = $date->copy();
            $date->addWeeks(max(1, (int) $every));
        }

        return $dates;
    }
}
