<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Concerns\LogsRecordView;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AccountLifecycleActions;
use App\Filament\Support\MembershipReviewActions;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewUser extends ViewRecord
{
    use LogsRecordView;

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            MembershipReviewActions::approve(),
            MembershipReviewActions::reject(),
            MembershipReviewActions::appointHonorary(),
            EditAction::make(),
            ActionGroup::make(AccountLifecycleActions::all())
                ->label('Account')
                ->icon('heroicon-m-user-circle')
                ->color('gray')
                ->button(),
        ];
    }
}
