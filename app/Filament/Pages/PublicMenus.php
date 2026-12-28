<?php

namespace App\Filament\Pages;

use App\Models\PublicMenu;
use App\Models\PublicPage;
use App\Support\PublicPageBlocks;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Editor for the public website's header and footer menu (the one
 * App\Models\PublicMenu row).
 *
 * @property-read Schema $form
 */
class PublicMenus extends Page
{
    use HasPageShield;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Bars3;

    protected static string|null|UnitEnum $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Website menus';

    protected static ?string $title = 'Website menus';

    protected static ?string $slug = 'public-menus';

    // Only renders content() below.
    protected string $view = 'filament.pages.privacy-policy';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(PublicMenu::current()->only(['header', 'footer']));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Header')
                    ->description('Along the top of the public website. Items for an unpublished page are hidden until it is published.')
                    ->components([self::items('header', submenus: true)]),
                Section::make('Footer')
                    ->components([self::items('footer', submenus: false)]),
            ])
            ->statePath('data');
    }

    protected static function items(string $name, bool $submenus): Repeater
    {
        return Repeater::make($name)
            ->hiddenLabel()
            ->reorderableWithDragAndDrop()
            ->collapsible()
            ->collapsed()
            ->defaultItems(0)
            ->columns(2)
            ->addActionLabel('Add item')
            ->itemLabel(fn (array $state): ?string => ($state['label'] ?? null) ?: (self::pages()[$state['page_id'] ?? null] ?? null))
            ->components([
                Select::make('page_id')
                    ->label('Page')
                    ->placeholder('No page')
                    ->options(fn (): array => self::pages())
                    ->live(),
                TextInput::make('url')
                    ->label('Or another address')
                    ->helperText('E.g. /faq, /dashboard or a full web address.'.($submenus ? ' Leave both empty for an item that only opens its submenu.' : ''))
                    ->regex(PublicPageBlocks::LINK_PATTERN)
                    ->validationMessages(['regex' => 'Use a path like /dashboard or a full web address.'])
                    ->maxLength(255)
                    ->hidden(fn (Get $get): bool => filled($get('page_id'))),
                TextInput::make('label')
                    ->label('Text (Dutch)')
                    ->helperText('Leave empty to use the page\'s title.')
                    ->required(fn (Get $get): bool => blank($get('page_id')))
                    ->maxLength(60),
                TextInput::make('label_en')
                    ->label('Text (English)')
                    ->maxLength(60),
                ...($submenus ? [
                    self::items('children', submenus: false)
                        ->hiddenLabel(false)
                        ->label('Submenu')
                        ->addActionLabel('Add submenu item')
                        ->columnSpanFull(),
                ] : []),
            ]);
    }

    /**
     * @return array<int, string>
     */
    protected static function pages(): array
    {
        return once(fn (): array => PublicPage::query()
            ->orderBy('title')
            ->get(['id', 'title', 'is_published'])
            ->mapWithKeys(fn (PublicPage $page): array => [$page->id => $page->title.($page->is_published ? '' : ' (not published)')])
            ->all());
    }

    public function save(): void
    {
        $state = $this->form->getState();

        PublicMenu::current()->update([
            'header' => array_values($state['header'] ?? []),
            'footer' => array_values($state['footer'] ?? []),
        ]);

        Notification::make()
            ->success()
            ->title('Menus saved')
            ->send();
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save')
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ])->key('form-actions'),
                    ]),
            ]);
    }
}
