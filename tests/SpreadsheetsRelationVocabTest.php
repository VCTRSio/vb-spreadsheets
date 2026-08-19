<?php

declare(strict_types=1);

/**
 * Pins the spreadsheets edge vocabulary.
 *
 * Two independent things are asserted on purpose:
 *
 *  1. The literal on-disk strings. entity_references rows already contain these
 *     exact values, so they are a data contract — if aliasing core ever changed
 *     one, that is a silent data-compatibility break and this test fails.
 *  2. The aliasing itself, so the constants cannot silently drift back to
 *     hand-rolled literals.
 *
 * Together they prove the v1.1.3 alias is byte-identical on disk.
 */

use App\Support\EntityRelation;
use App\Support\EntityType;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

require_once __DIR__.'/sh_bootstrap.php';

it('pins the on-disk entity-type strings the plugin writes', function () {
    expect(SpreadsheetsRelation::SOURCE_TYPE)->toBe('vb-spreadsheets.record')
        ->and(SpreadsheetsRelation::VAULT_TARGET_TYPE)->toBe('vault.document')
        ->and(SpreadsheetsRelation::INVENTORY_TARGET_TYPE)->toBe('inventory.vehicle')
        ->and(SpreadsheetsRelation::STAFF_TARGET_TYPE)->toBe('staff.employee');
});

it('aliases the core EntityType registry for its target types', function () {
    expect(SpreadsheetsRelation::VAULT_TARGET_TYPE)->toBe(EntityType::VAULT_DOCUMENT)
        ->and(SpreadsheetsRelation::INVENTORY_TARGET_TYPE)->toBe(EntityType::INVENTORY_VEHICLE)
        ->and(SpreadsheetsRelation::STAFF_TARGET_TYPE)->toBe(EntityType::STAFF_EMPLOYEE)
        ->and(EntityType::isValid(SpreadsheetsRelation::VAULT_TARGET_TYPE))->toBeTrue()
        ->and(EntityType::isValid(SpreadsheetsRelation::INVENTORY_TARGET_TYPE))->toBeTrue()
        ->and(EntityType::isValid(SpreadsheetsRelation::STAFF_TARGET_TYPE))->toBeTrue();
});

it('keeps the plugin-owned source type out of the core registry', function () {
    // Source types are namespaced to this plugin; EntityType catalogs only the
    // shared cross-plugin nouns, so this one is correctly absent.
    expect(EntityType::isValid(SpreadsheetsRelation::SOURCE_TYPE))->toBeFalse();
});

it('pins the on-disk relation verbs it writes', function () {
    expect(SpreadsheetsRelation::EVIDENCE)->toBe('evidence')
        ->and(SpreadsheetsRelation::ABOUT)->toBe('about')
        ->and(SpreadsheetsRelation::STEWARDED_BY)->toBe('stewarded_by');
});

it('aliases the core EntityRelation vocabulary for its verbs', function () {
    expect(SpreadsheetsRelation::EVIDENCE)->toBe(EntityRelation::EVIDENCE)
        ->and(SpreadsheetsRelation::ABOUT)->toBe(EntityRelation::ABOUT)
        ->and(SpreadsheetsRelation::STEWARDED_BY)->toBe(EntityRelation::STEWARDED_BY);
});

it('uses relation verbs core recognises as valid', function () {
    expect(EntityRelation::isValid(SpreadsheetsRelation::EVIDENCE))->toBeTrue()
        ->and(EntityRelation::isValid(SpreadsheetsRelation::ABOUT))->toBeTrue()
        ->and(EntityRelation::isValid(SpreadsheetsRelation::STEWARDED_BY))->toBeTrue();
});
