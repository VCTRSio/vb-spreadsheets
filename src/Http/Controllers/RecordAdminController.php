<?php

namespace Vctrs\Plugins\VbSpreadsheets\Http\Controllers;

use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

class RecordAdminController extends AdminController
{
    protected function model(): string
    {
        return SpreadsheetRecord::class;
    }

    protected function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'embed_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'external_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    protected function permission(): string
    {
        return 'spreadsheets.admin.manage.rooftop';
    }

    protected function procedurePrefix(): string
    {
        return 'spreadsheets';
    }
}
