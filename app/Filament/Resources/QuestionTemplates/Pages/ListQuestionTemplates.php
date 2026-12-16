<?php

namespace App\Filament\Resources\QuestionTemplates\Pages;

use App\Filament\Resources\QuestionTemplates\QuestionTemplateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListQuestionTemplates extends ListRecords
{
    protected static string $resource = QuestionTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
