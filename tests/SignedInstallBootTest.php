<?php

declare(strict_types=1);

/**
 * THE proof: the shipping Spreadsheets plugin, packaged and SIGNED with the real
 * VCTRS first-party key, installs into the app, boots its server code, serves an
 * enveloped JSON route over HTTP, and creates its schema with fail-closed RLS.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code
 * plugins that never boot in a web request → routes 404). The plugin tree is
 * mounted read-only at env SH_SRC; the keypair comes from env SH_PRIV / SH_PUB —
 * never hardcoded, never committed.
 */

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

require_once __DIR__.'/sh_bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-spreadsheets'));
});

it('installs the signed vb-spreadsheets, boots it, serves an enveloped route, and creates its schema', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('SH_PRIV'))->not->toBeFalse();
    expect(is_dir(shSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = shBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    shInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-spreadsheets')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-spreadsheets'))->toBeTrue();

    // Migration ran: the table exists…
    expect(Schema::hasTable('spreadsheets_records'))->toBeTrue();

    // …with FORCE RLS + the fail-closed policy reproduced on the installed table.
    $forced = \Illuminate\Support\Facades\DB::selectOne(
        'SELECT relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ['public.spreadsheets_records']
    );
    expect($forced?->relforcerowsecurity)->toBeTrue();

    // A session-authed enveloped read route resolves (200 + {status:success}),
    // proving src/routes.php loaded — NOT the 404 the vb-native spike caught.
    SpreadsheetRecord::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'Boot Sheet', 'source_type' => 'google_sheet',
        'embed_url' => 'https://docs.google.com/spreadsheets/d/boot/preview',
        'external_url' => 'https://docs.google.com/spreadsheets/d/boot/edit',
        'display_order' => 0, 'created_by' => $user->id,
    ]);

    $this->actingAs($user)
        ->getJson('/api/v1/spreadsheets/records')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.records.0.name', 'Boot Sheet');
});
