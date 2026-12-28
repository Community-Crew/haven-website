<?php

namespace App\Filament\Resources\PublicPages\Pages;

use App\Filament\Resources\PublicPages\PublicPageResource;
use App\Models\PublicPage;
use App\Models\PublicPageVersion;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Opens the draft if there is one. "Save and publish" writes the form to the
 * page itself and drops the draft; "Save as draft" leaves what visitors see
 * alone.
 *
 * @property PublicPage $record
 */
class EditPublicPage extends EditRecord
{
    protected static string $resource = PublicPageResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->record->draft === null
            ? null
            : 'You are editing a draft. Visitors don\'t see these changes until you save the page.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->icon(Heroicon::Eye)
                ->color('gray')
                ->tooltip('Shows the page as last saved, draft included. The link works for a day, for anyone who has it.')
                ->url(fn (): string => $this->record->previewUrl(), shouldOpenInNewTab: true),
            ActionGroup::make([
                Action::make('restoreVersion')
                    ->label('Earlier versions')
                    ->icon(Heroicon::Clock)
                    ->modalDescription('Opens the chosen version as a draft, so you can check it before saving the page. It replaces the current draft, if there is one.')
                    ->modalSubmitActionLabel('Open as draft')
                    ->schema([
                        Select::make('version')
                            ->options(fn (): array => $this->record->versions()
                                ->with('user:id,name')
                                ->get()
                                ->mapWithKeys(fn (PublicPageVersion $version): array => [
                                    $version->id => $version->created_at->format('d-m-Y H:i').' - '.($version->user?->name ?? 'unknown'),
                                ])
                                ->all())
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        $this->record->restoreAsDraft($this->record->versions()->findOrFail($data['version']));
                        $this->reopen('Version opened as a draft');
                    }),
                Action::make('discardDraft')
                    ->icon(Heroicon::Trash)
                    ->color('danger')
                    ->visible(fn (): bool => $this->record->draft !== null)
                    ->requiresConfirmation()
                    ->modalDescription('Throws the draft away and goes back to the page as visitors see it.')
                    ->action(function (): void {
                        $this->record->update(['draft' => null]);
                        $this->reopen('Draft discarded');
                    }),
                DeleteAction::make(),
            ]),
        ];
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->label('Save page'),
            Action::make('saveDraft')
                ->label('Save as draft')
                ->color('gray')
                ->action('saveDraft'),
            $this->getCancelFormAction(),
        ];
    }

    public function saveDraft(): void
    {
        $this->authorizeAccess();
        $this->record->update(['draft' => $this->form->getState()]);
        $this->reopen('Draft saved');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, ...($this->record->draft ?? [])];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return [...$data, 'draft' => null];
    }

    protected function reopen(string $message): void
    {
        $this->record->refresh();
        $this->fillForm();

        Notification::make()->success()->title($message)->send();
    }
}
