<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Support;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges.
 * EVIDENCE/ABOUT reuse core App\Support\EntityRelation's shared string values verbatim;
 * link() does not validate against the core enum, so we redeclare here to keep this
 * Expand pass self-contained and zero-core.
 */
final class SpreadsheetsRelation
{
    public const SOURCE_TYPE = 'vb-spreadsheets.record';

    /** record → the vault document that backs / evidences it. */
    public const EVIDENCE = 'evidence';

    public const VAULT_TARGET_TYPE = 'vault.document';

    /** record → an inventory vehicle the sheet is about (target_id = VIN). */
    public const ABOUT = 'about';

    public const INVENTORY_TARGET_TYPE = 'inventory.vehicle';

    /** record → the staff employee who stewards it (target_id = employee id). */
    public const STEWARDED_BY = 'stewarded_by';

    public const STAFF_TARGET_TYPE = 'staff.employee';
}
