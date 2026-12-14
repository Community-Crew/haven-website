<?php

namespace App\Filament\Resources\Sublets\Pages;

use App\Filament\Resources\Sublets\SubletResource;
use App\Models\User;
use App\Services\SubletService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ListSublets extends ListRecords
{
    protected static string $resource = SubletResource::class;

    protected ?string $subheading = 'Residents sublet their unit from the app; creating the code there is their OK. The board can create one for them too. A sublet ends by itself after its last day.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New sublet')
                ->icon('heroicon-m-plus')
                ->authorize('create')
                ->modalDescription('For a resident who asked the board instead of using the app. The subletter activates their account with the code you get.')
                ->schema([
                    Select::make('resident_id')
                        ->label('Resident')
                        ->searchable()
                        ->required()
                        ->getSearchResultsUsing(fn (string $search): array => self::eligibleResidents()
                            ->where(fn (Builder $query) => $query
                                ->where('name', 'ilike', "%{$search}%")
                                ->orWhere('email', 'ilike', "%{$search}%"))
                            ->limit(50)
                            ->get()
                            ->mapWithKeys(fn (User $user) => [$user->id => self::label($user)])
                            ->all())
                        ->getOptionLabelUsing(fn ($value): ?string => ($user = User::with('unit')->find($value)) ? self::label($user) : null),
                    DatePicker::make('starts_on')
                        ->label('First day')
                        ->required()
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->default(today())
                        ->minDate(today())
                        ->live(),
                    DatePicker::make('ends_on')
                        ->label('Last day')
                        ->helperText('The sublet ends by itself the night after.')
                        ->required()
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->minDate(fn (Get $get) => $get('starts_on') ? Carbon::parse($get('starts_on'))->addDay() : today()->addDay())
                        ->after('starts_on'),
                    Checkbox::make('resident_agreed')
                        ->label('The resident agreed to this sublet')
                        ->accepted()
                        ->dehydrated(false),
                ])
                ->action(function (array $data, SubletService $sublets, Action $action) {
                    $resident = User::findOrFail($data['resident_id']);

                    try {
                        $sublet = $sublets->create(
                            $resident,
                            Carbon::parse($data['starts_on']),
                            Carbon::parse($data['ends_on']),
                            Auth::user(),
                        );
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title('Could not create the sublet')
                            ->body(collect($e->errors())->flatten()->first())
                            ->danger()
                            ->send();

                        $action->halt();
                    }

                    Notification::make()
                        ->title("Sublet code: {$sublet->code}")
                        ->body("Give this to the person subletting {$resident->name}'s unit; they enter it when activating their account. You can find it in the list again until it's used.")
                        ->success()
                        ->persistent()
                        ->send();
                }),
        ];
    }

    /**
     * Same rules as SubletService::whyCannotSublet(), as a query.
     */
    protected static function eligibleResidents(): Builder
    {
        return User::query()
            ->currentResidents()
            ->whereNotNull('unit_id')
            ->whereDoesntHave('subletIn')
            ->whereDoesntHave('subletsOut', fn (Builder $sublets) => $sublets->open())
            ->with('unit')
            ->orderBy('name');
    }

    protected static function label(User $user): string
    {
        return $user->unit ? "{$user->name} · {$user->unit->name}" : $user->name;
    }
}
