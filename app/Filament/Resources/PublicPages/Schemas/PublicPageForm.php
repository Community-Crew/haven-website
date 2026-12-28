<?php

namespace App\Filament\Resources\PublicPages\Schemas;

use App\Filament\Support\MediaRichEditor;
use App\Models\Agenda;
use App\Models\FaqCategory;
use App\Models\Media;
use App\Models\PublicPage;
use App\Support\PublicPageBlocks;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class PublicPageForm
{
    protected const MEDIA_COLLECTION = 'public-pages';

    protected const LINK_HELP = 'A page on this site (e.g. /about-us) or a full web address.';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Page')
                    ->description('English is optional everywhere - anything left empty is shown in Dutch.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->components([
                        ...self::text('title', 'Title', required: true),
                        ...self::textarea('summary', 'Summary', help: 'One or two sentences, shown under the title and in search results.'),
                        TextInput::make('slug')
                            ->label('Address')
                            ->prefix('/')
                            ->helperText('Leave empty on a new page to make it from the Dutch title. If you change it later, the old address keeps working.')
                            ->required(fn (string $operation): bool => $operation === 'edit')
                            ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')
                            ->notIn(PublicPage::RESERVED_SLUGS)
                            ->validationMessages([
                                'regex' => 'Use only lowercase letters, digits and single dashes.',
                                'not_in' => 'The website uses this address itself.',
                            ])
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),
                        Toggle::make('is_published')
                            ->label('Published')
                            ->helperText('Unpublished pages are hidden from the website.')
                            ->default(false),
                        DateTimePicker::make('publish_at')
                            ->label('Publish from')
                            ->helperText('Optional. A published page stays hidden until this moment.')
                            ->seconds(false),
                        Toggle::make('is_home')
                            ->label('Home page')
                            ->helperText('Shown at the start of the website, instead of the page chosen before.')
                            ->default(false),
                    ]),

                Section::make('Search and sharing')
                    ->description('How the page looks in search results, and when someone shares its link. All optional.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->collapsible()
                    ->collapsed()
                    ->components([
                        ...self::text('seo_title', 'Title in search results', help: 'Leave empty to use the page\'s title.'),
                        self::image('share_image', 'Photo with a shared link')
                            ->helperText('Leave empty to use the photo of the first banner.'),
                    ]),

                Section::make('Content')
                    ->columnSpanFull()
                    ->components([
                        Builder::make('blocks')
                            ->hiddenLabel()
                            ->addActionLabel('Add block')
                            ->reorderableWithDragAndDrop()
                            ->collapsible()
                            ->cloneable()
                            ->blockNumbers(false)
                            ->blockPickerColumns(2)
                            ->default([])
                            ->blocks(self::blocks()),
                    ]),
            ]);
    }

    /**
     * One per type in PublicPageBlocks.
     *
     * @return list<Block>
     */
    protected static function blocks(): array
    {
        return [
            self::block('rich_text', 'Text', Heroicon::DocumentText, [
                ...self::richText('content', 'Text', required: true),
            ]),
            self::block('hero', 'Banner', Heroicon::Photo, [
                ...self::text('title', 'Title', required: true),
                ...self::text('subtitle', 'Subtitle'),
                self::image('image', 'Background photo'),
                ...self::text('button_label', 'Button text', max: 60),
                self::link('button_url', 'Button link')
                    ->requiredWith('button_label'),
            ]),
            self::block('image_text', 'Photo with text', Heroicon::ViewColumns, [
                ...self::text('title', 'Title'),
                ...self::richText('content', 'Text', required: true),
                self::image('image', 'Photo', required: true),
                ...self::text('alt', 'Photo description', help: 'What the photo shows, for people who can\'t see it.'),
                Select::make('image_side')
                    ->label('Photo on the')
                    ->options(['left' => 'Left', 'right' => 'Right'])
                    ->default('left')
                    ->selectablePlaceholder(false),
            ]),
            self::block('gallery', 'Photo gallery', Heroicon::Squares2x2, [
                ...self::text('title', 'Title'),
                self::image('images', 'Photos', required: true)
                    ->multiple()
                    ->reorderable()
                    ->appendFiles(),
            ]),
            self::block('cards', 'Cards', Heroicon::RectangleGroup, [
                ...self::text('title', 'Title'),
                Repeater::make('items')
                    ->label('Cards')
                    ->columnSpanFull()
                    ->columns(2)
                    ->minItems(1)
                    ->collapsible()
                    ->cloneable()
                    ->itemLabel(fn (array $state): ?string => $state['title'] ?? null)
                    ->addActionLabel('Add card')
                    ->components([
                        ...self::text('title', 'Title', required: true),
                        ...self::textarea('text', 'Text', max: 500),
                        TextInput::make('icon')
                            ->helperText('A single emoji, e.g. 📷')
                            ->maxLength(16),
                        self::link('url', 'Link'),
                        self::image('image', 'Photo'),
                    ]),
            ]),
            self::block('buttons', 'Buttons', Heroicon::CursorArrowRays, [
                Repeater::make('items')
                    ->label('Buttons')
                    ->columnSpanFull()
                    ->columns(2)
                    ->minItems(1)
                    ->maxItems(4)
                    ->itemLabel(fn (array $state): ?string => $state['label'] ?? null)
                    ->addActionLabel('Add button')
                    ->components([
                        ...self::text('label', 'Text', required: true, max: 60),
                        self::link('url', 'Link')
                            ->required(),
                        Select::make('style')
                            ->options(['primary' => 'Filled', 'secondary' => 'Outlined'])
                            ->default('primary')
                            ->selectablePlaceholder(false),
                    ]),
            ]),
            self::block('quote', 'Quote', Heroicon::ChatBubbleBottomCenterText, [
                ...self::textarea('text', 'Quote', required: true, max: 500),
                TextInput::make('author')
                    ->label('Who said it')
                    ->maxLength(255),
            ]),
            self::block('video', 'Video', Heroicon::PlayCircle, [
                ...self::text('title', 'Title'),
                TextInput::make('url')
                    ->label('YouTube or Vimeo link')
                    ->helperText('Visitors only connect to YouTube or Vimeo once they press play.')
                    ->required()
                    ->regex(PublicPageBlocks::VIDEO_PATTERN)
                    ->validationMessages(['regex' => 'Paste a link to a YouTube or Vimeo video.'])
                    ->maxLength(255)
                    ->columnSpanFull(),
            ]),
            self::block('rooms', 'Live: rooms', Heroicon::HomeModern, [
                ...self::text('title', 'Title', help: 'Shows all shared rooms, always up to date.'),
            ]),
            self::block('agenda', 'Live: agenda', Heroicon::CalendarDays, [
                ...self::text('title', 'Title'),
                Select::make('agenda_id')
                    ->label('Agenda')
                    ->helperText('Only public agendas can be shown.')
                    ->placeholder('All public agendas')
                    ->options(fn (): array => Agenda::query()->where('public', true)->orderBy('name')->pluck('name', 'id')->all()),
                TextInput::make('limit')
                    ->label('How many activities')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(20)
                    ->default(5)
                    ->required(),
            ]),
            self::block('board', 'Live: board members', Heroicon::UserGroup, [
                ...self::text('title', 'Title', help: 'Shows everyone whose position is marked public.'),
                Select::make('show')
                    ->options(['all' => 'Board and commissions', 'board' => 'Only the board', 'commissions' => 'Only commissions'])
                    ->default('all')
                    ->selectablePlaceholder(false),
            ]),
            self::block('faq', 'Live: FAQ', Heroicon::QuestionMarkCircle, [
                ...self::text('title', 'Title'),
                Select::make('category_id')
                    ->label('Category')
                    ->placeholder('All categories')
                    ->helperText('Only public questions are shown. A link below them leads to the whole FAQ, at /faq.')
                    ->options(fn (): array => FaqCategory::query()->where('is_public', true)->orderBy('sort_order')->pluck('title', 'id')->all()),
                TextInput::make('limit')
                    ->label('How many questions')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(20)
                    ->default(5)
                    ->required(),
            ]),
        ];
    }

    protected static function block(string $type, string $label, Heroicon $icon, array $fields): Block
    {
        return Block::make($type)
            // Collapsed blocks show what's in them.
            ->label(fn (?array $state): string => filled($title = $state['title'] ?? null) ? "{$label}: {$title}" : $label)
            ->icon($icon)
            ->columns(2)
            ->components($fields);
    }

    /**
     * @return array{TextInput, TextInput}
     */
    protected static function text(string $name, string $label, bool $required = false, int $max = 255, ?string $help = null): array
    {
        return [
            TextInput::make($name)->label("{$label} (Dutch)")->required($required)->maxLength($max)->helperText($help),
            TextInput::make("{$name}_en")->label("{$label} (English)")->maxLength($max),
        ];
    }

    /**
     * @return array{Textarea, Textarea}
     */
    protected static function textarea(string $name, string $label, bool $required = false, int $max = 255, ?string $help = null): array
    {
        return [
            Textarea::make($name)->label("{$label} (Dutch)")->required($required)->rows(2)->maxLength($max)->helperText($help),
            Textarea::make("{$name}_en")->label("{$label} (English)")->rows(2)->maxLength($max),
        ];
    }

    protected static function richText(string $name, string $label, bool $required = false): array
    {
        return [
            MediaRichEditor::make($name, self::MEDIA_COLLECTION)->label("{$label} (Dutch)")->required($required)->columnSpanFull(),
            MediaRichEditor::make("{$name}_en", self::MEDIA_COLLECTION)->label("{$label} (English)")->columnSpanFull(),
        ];
    }

    protected static function link(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->helperText(self::LINK_HELP)
            ->regex(PublicPageBlocks::LINK_PATTERN)
            ->validationMessages(['regex' => self::LINK_HELP])
            ->maxLength(255);
    }

    protected static function image(string $name, string $label, bool $required = false): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            ->disk('hetzner')
            ->directory('media/'.self::MEDIA_COLLECTION)
            ->visibility('private')
            ->image()
            ->required($required)
            ->columnSpanFull()
            ->saveUploadedFileUsing(
                fn (TemporaryUploadedFile $file) => Media::createFromUploadedFile($file, self::MEDIA_COLLECTION)->path
            );
    }
}
