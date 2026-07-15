<?php

namespace Vctrs\Plugins\VbSpreadsheets\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRecordRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:200',
            'sourceType' => 'required|in:google_sheet,microsoft_embed,vault_excel',
            'url' => 'required_if:sourceType,google_sheet,microsoft_embed|nullable|url|max:1000',
            'vaultDocumentId' => 'required_if:sourceType,vault_excel|nullable|uuid',
            'description' => 'nullable|string|max:2000',
            'category' => 'nullable|string|max:100',
            'displayOrder' => 'nullable|integer|min:0',
        ];
    }
}
