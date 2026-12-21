<?php

namespace App\Filament\Resources\AgendaExports\RelationManagers;

use App\Models\AgendaExport;
use App\Models\AgendaExportRun;
use App\Services\AgendaExport\AgendaExportService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every week or month made: download the poster or the image, copy the
 * text for the WhatsApp group, (re)mail it, or make it again after a
 * late change to the agenda.
 */
class RunsRelationManager extends RelationManager
{
    protected static string $relationship = 'runs';

    protected static ?string $title = 'Exports made';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('period_start')
                    ->label('Period')
                    ->state(fn (AgendaExportRun $record) => app(AgendaExportService::class)->periodLabel($this->export(), $record->period_start, $record->period_end)),
                TextColumn::make('item_count')->label('Activities'),
                TextColumn::make('mailed_at')->label('Mailed')->dateTime('j M H:i')->placeholder('Not mailed'),
                TextColumn::make('updated_at')->label('Made')->since(),
            ])
            ->defaultSort('period_start', 'desc')
            ->recordActions([
                Action::make('text')
                    ->label('WhatsApp text')
                    ->icon(Heroicon::ChatBubbleLeftEllipsis)
                    ->modalHeading('Text for the WhatsApp group')
                    ->modalDescription('Copy it and paste it in the group, with the image.')
                    ->schema([
                        TextEntry::make('text')
                            ->hiddenLabel()
                            ->state(fn (AgendaExportRun $record) => $record->text)
                            ->copyable()
                            ->copyMessage('Copied')
                            ->extraAttributes(['style' => 'white-space: pre-wrap; font-family: ui-monospace, monospace; font-size: 0.85rem']),
                    ])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                $this->downloadAction('image', 'Image', Heroicon::Photo, 'png'),
                $this->downloadAction('pdf', 'Poster', Heroicon::DocumentText, 'pdf'),
                Action::make('mail')
                    ->label(fn (AgendaExportRun $record) => $record->mailed_at ? 'Mail again' : 'Mail')
                    ->icon(Heroicon::Envelope)
                    ->visible(fn () => filled($this->export()->recipients) && $this->canEditExport())
                    ->requiresConfirmation()
                    ->modalDescription(fn () => 'To '.implode(', ', $this->export()->recipients).'.')
                    ->action(function (AgendaExportRun $record, AgendaExportService $exports) {
                        $record->setRelation('export', $this->export());
                        $sent = $exports->mail($record, again: true);

                        Notification::make()->success()->title("Mailed to {$sent} ".str('address')->plural($sent))->send();
                    }),
                Action::make('remake')
                    ->label('Make again')
                    ->icon(Heroicon::ArrowPath)
                    ->visible(fn () => $this->canEditExport())
                    ->requiresConfirmation()
                    ->modalDescription('With the agenda as it is now. It isn\'t mailed again by itself.')
                    ->action(function (AgendaExportRun $record, AgendaExportService $exports) {
                        $run = $exports->generate($this->export(), $record->period_start);

                        Notification::make()->success()->title("Made again: {$run->item_count} ".str('activity')->plural($run->item_count))->send();
                    }),
                DeleteAction::make()->visible(fn () => $this->canEditExport()),
            ]);
    }

    private function downloadAction(string $name, string $label, Heroicon $icon, string $extension): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->action(function (AgendaExportRun $record) use ($name, $extension): ?StreamedResponse {
                $path = $name === 'pdf' ? $record->pdf_path : $record->image_path;
                $disk = Storage::disk(AgendaExportRun::DISK);

                if (! $path || ! $disk->exists($path)) {
                    Notification::make()->danger()->title('The file is gone; use "Make again".')->send();

                    return null;
                }

                $record->setRelation('export', $this->export());

                return $disk->download($path, $record->fileStem().'.'.$extension);
            });
    }

    private function export(): AgendaExport
    {
        /** @var AgendaExport */
        return $this->getOwnerRecord();
    }

    private function canEditExport(): bool
    {
        return auth()->user()?->can('update', $this->export()) ?? false;
    }
}
