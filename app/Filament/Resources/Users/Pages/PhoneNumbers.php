<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\PhoneActions;
use App\Models\User;
use App\Support\Phone;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Every account's phone number in one list: who has verified theirs, who
 * hasn't, who has none, and which numbers are on more than one account.
 * Numbers are stored encrypted, so lookups and the shared-number check go
 * through User::hashPhone().
 */
class PhoneNumbers extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = UserResource::class;

    protected string $view = 'filament.resources.users.pages.phone-numbers';

    protected static ?string $title = 'Phone numbers';

    /** @var array<string, int>|null */
    protected ?array $sharedCounts = null;

    public static function canAccess(array $parameters = []): bool
    {
        return (bool) Auth::user()?->can('ViewAny:User');
    }

    public function getBreadcrumbs(): array
    {
        return [UserResource::getUrl('index') => 'Members & users', 'Phone numbers'];
    }

    public function getSubheading(): ?string
    {
        $accounts = $this->accounts();

        $parts = [
            (clone $accounts)->whereNotNull('phone_verified_at')->count().' verified',
            (clone $accounts)->whereNotNull('phone')->whereNull('phone_verified_at')->count().' not verified',
            (clone $accounts)->whereNull('phone')->count().' without a number',
        ];

        $shared = (clone $accounts)->withSharedPhone()->count();

        if ($shared > 0) {
            $parts[] = "{$shared} on a shared number";
        }

        return implode(' · ', $parts);
    }

    protected function getHeaderActions(): array
    {
        return [PhoneActions::toggleRequired()];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->accounts()->with('unit'))
            ->defaultSort('name')
            // A number is typed with spaces ("06 1234 5678") and only
            // matches whole, so the search can't be split into words.
            ->splitSearchTerms(false)
            ->columns([
                TextColumn::make('name')
                    ->description(fn (User $record): ?string => $record->email)
                    ->searchable(['name', 'email'])
                    ->sortable(),
                TextColumn::make('unit.name')
                    ->label('Unit')
                    ->placeholder('-'),
                TextColumn::make('phone')
                    ->label('Number')
                    ->placeholder('none')
                    ->fontFamily('mono')
                    // Encrypted, so no LIKE: a full number is hashed and
                    // matched exactly.
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        try {
                            $hash = User::hashPhone(Phone::normalize($search));
                        } catch (Throwable) {
                            return $query;
                        }

                        return $query->where('phone_hash', $hash);
                    }),
                TextColumn::make('phone_status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (User $record): string => self::status($record))
                    ->color(fn (User $record): string => match (self::status($record)) {
                        'Verified' => 'success',
                        'Not verified' => 'warning',
                        'Looks made up' => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (User $record): ?string => $record->phone_verified_at
                        ? 'since '.$record->phone_verified_at->format('d/m/Y')
                        : null),
                TextColumn::make('shared')
                    ->label('Shared')
                    ->badge()
                    ->color('danger')
                    ->state(fn (User $record): ?string => ($count = $this->sharedCount($record)) > 1
                        ? "{$count} accounts"
                        : null)
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'verified' => 'Verified',
                        'unverified' => 'Not verified',
                        'missing' => 'No number',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'verified' => $query->whereNotNull('phone_verified_at'),
                        'unverified' => $query->whereNotNull('phone')->whereNull('phone_verified_at'),
                        'missing' => $query->whereNull('phone'),
                        default => $query,
                    }),
                Filter::make('shared')
                    ->label('On a shared number')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->withSharedPhone()),
            ])
            ->recordActions([
                ActionGroup::make(PhoneActions::all()),
            ])
            ->recordUrl(fn (User $record): string => UserResource::getUrl('view', ['record' => $record]));
    }

    public static function status(User $user): string
    {
        return match (true) {
            blank($user->phone) => 'No number',
            $user->phone_verified_at !== null => 'Verified',
            ! Phone::isReal($user->phone) => 'Looks made up',
            default => 'Not verified',
        };
    }

    /**
     * Accounts that can still have a number: anonymized ones never do.
     */
    protected function accounts(): Builder
    {
        return User::query()->whereNull('anonymized_at');
    }

    protected function sharedCount(User $user): int
    {
        if ($user->phone_hash === null) {
            return 0;
        }

        $this->sharedCounts ??= User::query()
            ->whereNotNull('phone_hash')
            ->groupBy('phone_hash')
            ->havingRaw('COUNT(*) > 1')
            ->selectRaw('phone_hash, COUNT(*) as aggregate')
            ->pluck('aggregate', 'phone_hash')
            ->map(fn ($count): int => (int) $count)
            ->all();

        return $this->sharedCounts[$user->phone_hash] ?? 1;
    }
}
