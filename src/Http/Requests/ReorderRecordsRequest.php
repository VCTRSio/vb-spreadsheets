<?php

namespace Vctrs\Plugins\VbSpreadsheets\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReorderRecordsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Cap the array: without a max a caller could submit thousands of
            // ids and trigger N parallel UPDATEs. Mirrors the core .max(200).
            'order' => 'present|array|max:200',
            'order.*.recordId' => 'required|uuid',
            'order.*.displayOrder' => 'required|integer|min:0',
        ];
    }
}
