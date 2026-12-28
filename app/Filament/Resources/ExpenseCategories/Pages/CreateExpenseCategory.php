<?php

namespace App\Filament\Resources\ExpenseCategories\Pages;

use App\Filament\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateExpenseCategory extends CreateRecord
{
    protected static string $resource = ExpenseCategoryResource::class;

    protected function afterCreate(): void
    {
        $category = $this->getRecord();
        ActivityLogger::log('settings.expense_category_created', "Menambah kategori pengeluaran {$category->name} ({$category->key})", $category);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
