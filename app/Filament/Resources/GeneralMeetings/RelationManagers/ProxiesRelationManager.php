<?php

namespace App\Filament\Resources\GeneralMeetings\RelationManagers;

use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingProxy;
use App\Models\User;
use App\Services\GeneralMeetingService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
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

/**
 * Proxies (machtigingen): a member who can't come lets another vote for
 * them. A proxy only counts while the proxy holder is in the room and the
 * member who gave it isn't.
 */
class ProxiesRelationManager extends RelationManager
{
    protected static string $relationship = 'proxies';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Proxies');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            self::memberSelect('grantor_id', __('Member who can\'t come')),
            self::memberSelect('proxy_id', __('Votes for them'))
                ->rule(fn (Get $get, ?GeneralMeetingProxy $record) => function (string $attribute, $value, Closure $fail) use ($get, $record) {
                    $grantor = User::find($get('grantor_id'));
                    $proxy = User::find($value);

                    if ($grantor && $proxy && ($problem = app(GeneralMeetingService::class)->proxyProblem($this->getOwnerRecord(), $grantor, $proxy, $record))) {
                        $fail($problem);
                    }
                }),
            self::documentUpload(__('Written proxy'), __('Art. 15.4 wants it in writing: the signed letter, a photo of it, or the mail (PDF, image or .eml).')),
        ]);
    }

    /**
     * A private file for the board: a written proxy, or a mail with votes.
     */
    public static function documentUpload(string $label, string $help): FileUpload
    {
        return FileUpload::make('document_path')
            ->label($label)
            ->helperText($help)
            ->disk(GeneralMeeting::DOCUMENTS_DISK)
            ->directory(GeneralMeeting::DOCUMENTS_DIRECTORY)
            ->visibility('private')
            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'message/rfc822', 'text/plain'])
            ->maxSize(15 * 1024)
            ->storeFileNamesIn('document_name')
            ->downloadable()
            ->columnSpanFull();
    }

    private static function memberSelect(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => GeneralMeetingResource::memberOptions($search, votingOnly: true))
            ->getOptionLabelUsing(fn ($value) => ($user = User::find($value)) ? GeneralMeetingResource::memberLabel($user) : null)
            ->required();
    }

    public function table(Table $table): Table
    {
        $present = fn () => $this->getOwnerRecord()->presentUserIds();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['grantor', 'proxy']))
            ->columns([
                TextColumn::make('grantor.name')->label(__('Member who can\'t come'))->searchable(),
                TextColumn::make('proxy.name')->label(__('Votes for them'))->searchable(),
                IconColumn::make('document_path')
                    ->label(__('In writing'))
                    ->boolean()
                    ->state(fn (GeneralMeetingProxy $record) => $record->document_path !== null),
                IconColumn::make('counts')
                    ->label(__('Counts now'))
                    ->boolean()
                    ->tooltip(__('Only while the proxy holder is in the room and the member who gave it isn\'t.'))
                    ->state(fn (GeneralMeetingProxy $record) => in_array($record->proxy_id, $present(), true)
                        && ! in_array($record->grantor_id, $present(), true)),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('Add proxy'))
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
            ])
            ->recordActions([
                Action::make('download')
                    ->label(__('Download'))
                    ->icon(Heroicon::ArrowDownTray)
                    ->color('gray')
                    ->visible(fn (GeneralMeetingProxy $record) => $record->document_path !== null)
                    ->url(fn (GeneralMeetingProxy $record) => $record->documentUrl('document_path'), shouldOpenInNewTab: true),
                EditAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
                DeleteAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
            ]);
    }
}
