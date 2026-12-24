<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Concerns\LogsRecordView;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AccountLifecycleActions;
use App\Filament\Support\MembershipReviewActions;
use App\Filament\Support\PhoneActions;
use App\Filament\Support\PhotoActions;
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
            PhotoActions::manage(),
            PhotoActions::takeWithCamera(),
            ActionGroup::make(PhoneActions::all())
                ->label('Phone')
                ->icon('heroicon-m-device-phone-mobile')
                ->color('gray')
                ->button(),
            ActionGroup::make(AccountLifecycleActions::all())
                ->label('Account')
                ->icon('heroicon-m-user-circle')
                ->color('gray')
                ->button(),
        ];
    }
}
