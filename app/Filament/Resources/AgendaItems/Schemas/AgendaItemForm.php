<?php

namespace App\Filament\Resources\AgendaItems\Schemas;

use App\Enums\RegistrationAudience;
use App\Filament\Support\MediaCoverPicker;
use App\Filament\Support\MediaRichEditor;
use App\Models\QuestionTemplate;
use App\Models\User;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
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
            ->components([
                TextInput::make('title')
                    ->required()
                    ->columnSpanFull(),
                Select::make('agenda_id')
                    ->label('Agenda')
                    ->relationship('agenda', 'name')
                    ->searchable()
                    ->preload()
                    ->placeholder('Search or create a tag...')
                    ->createOptionForm([
                        TextInput::make('name')
                            ->required(),
                        Textarea::make('description')
                            ->required()
                            ->rows(4)
                            ->columnSpanFull(),
                        Toggle::make('public')
                            ->default(true)
                            ->required(),
                    ])
                    ->required(),
                TextInput::make('short_description')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                MediaRichEditor::make('description', 'agenda-items')
                    ->required()
                    ->columnSpanFull(),
                DateTimePicker::make('start_date')
                    ->required(),
                DateTimePicker::make('end_date')
                    ->required()
                    ->after('start_date'),
                Select::make('user_id')
                    ->label('Organiser')
                    ->relationship('user', 'name')
                    ->getOptionLabelFromRecordUsing(fn (User $record) => "{$record->name} ({$record->email})")
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('organisation_id')
                    ->label('Organisation')
                    ->relationship('organisation', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Section::make('Registration')
                    ->description('Let people sign up in the app. When it is full, new sign-ups go on a waiting list and move up when a spot frees.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('registration_enabled')
                            ->label('People sign up for this activity')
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
                    ]),
                Section::make('Item Image')
                    ->description('Manage the public cover image for this agenda item.')
                    ->schema(MediaCoverPicker::formComponents(self::COVER_STATE_KEY, self::COVER_COLLECTION)),
            ]);
    }
}
