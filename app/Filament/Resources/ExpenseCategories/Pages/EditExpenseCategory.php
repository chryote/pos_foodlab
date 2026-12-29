<?php

namespace App\Filament\Resources\ExpenseCategories\Pages;

use App\Filament\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditExpenseCategory extends EditRecord
{
    protected static string $resource = ExpenseCategoryResource::class;

    protected function afterSave(): void
    {
        $category = $this->getRecord();
        ActivityLogger::log('settings.expense_category_updated', "Mengubah kategori pengeluaran {$category->name} ({$category->key})", $category, $category->getChanges());
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
