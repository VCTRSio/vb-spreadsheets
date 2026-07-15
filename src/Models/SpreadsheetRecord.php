<?php

namespace Vctrs\Plugins\VbSpreadsheets\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $name
 * @property string|null $description
 * @property string|null $category
 * @property string $source_type
 * @property string|null $embed_url
 * @property string|null $external_url
 * @property string|null $vault_document_id
 * @property string|null $mime_type
 * @property int $display_order
 * @property string $created_by
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by_id
 * @property string|null $delete_reason
 * @property Carbon|null $edited_at
 * @property string|null $edited_by_id
 * @property int $edit_count
 */
class SpreadsheetRecord extends Model implements AdminManageableModel
{
    use AdminManageable, BelongsToTenant, HasStringUuid;

    protected $table = 'spreadsheets_records';

    protected $guarded = [];

    protected $casts = [
        'display_order' => 'integer',
        'edit_count' => 'integer',
        'deleted_at' => 'datetime',
        'edited_at' => 'datetime',
    ];
}
