<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Support;

use App\Support\EntityRelation;
use App\Support\EntityType;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges. Both halves
 * now ALIAS the core registries:
 *
 *  - relation VERBS  → App\Support\EntityRelation
 *  - entity TYPES    → App\Support\EntityType (the canonical type registry)
 *
 * Every aliased value is byte-identical to the string already stored in
 * entity_references, so aliasing is a no-op on disk — source cleanliness only.
 * Neither registry is a gate: link() validates against neither.
 *
 * ABOUT and STEWARDED_BY were promoted into core on 2026-08-06 FROM this plugin's own
 * vocabulary — core's EntityRelation docblocks name `vb-spreadsheets.record` as their
 * origin. Adopting them here is the promotion finally taking effect.
 *
 * CORRECTION (v1.1.3): earlier releases justified redeclaring these literals by
 * asserting core had no registry for them. That was wrong on both counts —
 * App\Support\EntityType existed the whole time and simply had no adopters, and
 * App\Support\EntityRelation had already been given these very verbs. The prior code
 * was correct and no stored data was ever affected; only the justification was wrong,
 * and the constants are now aliased as they should have been.
 *
 * SOURCE_TYPE stays a literal by design: plugin-owned source types are namespaced to
 * this plugin and have no core registry entry, because EntityType catalogs the shared
 * cross-plugin nouns rather than each plugin's own row types.
 */
final class SpreadsheetsRelation
{
    public const SOURCE_TYPE = 'vb-spreadsheets.record';

    /** record → the vault document that backs / evidences it. */
    public const EVIDENCE = EntityRelation::EVIDENCE;

    public const VAULT_TARGET_TYPE = EntityType::VAULT_DOCUMENT;

    /** record → an inventory vehicle the sheet is about (target_id = VIN). */
    public const ABOUT = EntityRelation::ABOUT;

    public const INVENTORY_TARGET_TYPE = EntityType::INVENTORY_VEHICLE;

    /** record → the staff employee who stewards it (target_id = employee id). */
    public const STEWARDED_BY = EntityRelation::STEWARDED_BY;

    public const STAFF_TARGET_TYPE = EntityType::STAFF_EMPLOYEE;
}
