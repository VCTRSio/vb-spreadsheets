<?php

use Illuminate\Validation\ValidationException;
use Vctrs\Plugins\VbSpreadsheets\Services\SpreadsheetSourceBuilder;

require_once __DIR__.'/sh_bootstrap.php';

function shBuildFor(string $type, ?string $url = null, ?string $vaultId = null): array
{
    return app(SpreadsheetSourceBuilder::class)
        ->build($type, 'rooftop', PLUGIN_TEST_TENANT, $url, $vaultId);
}

// ── google_sheet + microsoft_embed: fully testable standalone (no vault) ─────────

it('normalizes a google sheet url to /preview and keeps the original external', function () {
    $out = shBuildFor('google_sheet', 'https://docs.google.com/spreadsheets/d/abc123/edit#gid=0');

    expect($out['embed_url'])->toBe('https://docs.google.com/spreadsheets/d/abc123/preview')
        ->and($out['external_url'])->toBe('https://docs.google.com/spreadsheets/d/abc123/edit#gid=0')
        ->and($out['vault_document_id'])->toBeNull()
        ->and($out['mime_type'])->toBeNull();
});

it('rejects a non-google url for google_sheet', function () {
    shBuildFor('google_sheet', 'https://evil.example.com/spreadsheets/d/abc');
})->throws(ValidationException::class);

it('accepts an allowlisted microsoft host, embed == external', function () {
    $url = 'https://vctrs.sharepoint.com/:x:/r/sites/x/Doc.xlsx?web=1';
    $out = shBuildFor('microsoft_embed', $url);

    expect($out['embed_url'])->toBe($url)->and($out['external_url'])->toBe($url)
        ->and($out['vault_document_id'])->toBeNull();
});

it('rejects a non-allowlisted microsoft host', function () {
    shBuildFor('microsoft_embed', 'https://not-microsoft.example.com/Doc.xlsx');
})->throws(ValidationException::class);

it('accepts every allowlisted microsoft host family', function () {
    foreach ([
        'https://vctrs.sharepoint.com/x',
        'https://vctrs.office.com/x',
        'https://excel.officeapps.live.com/x',
        'https://onedrive.live.com/x',
        'https://1drv.ms/x',
    ] as $url) {
        $out = shBuildFor('microsoft_embed', $url);
        expect($out['embed_url'])->toBe($url);
    }
});

// ── vault_excel: requires the sibling vault plugin → skipped standalone (Gotcha #10)

it('builds vault_excel values from a resolved document, nulling the urls', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    shBindTenant($u->id);

    $doc = \Vctrs\Plugins\Vault\Models\Document::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'title' => 'N', 'document_class' => 'sop', 'current_state' => 'draft',
        'current_version' => 1, 'created_by' => $u->id,
    ]);
    \Vctrs\Plugins\Vault\Models\DocumentVersion::create([
        'document_id' => $doc->id, 'version' => 1,
        'storage_key' => "vault/{$doc->id}/1/f.xlsx",
        'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'uploaded_by' => $u->id, 'extraction_status' => 'pending',
    ]);

    $out = shBuildFor('vault_excel', null, $doc->id);

    expect($out['embed_url'])->toBeNull()->and($out['external_url'])->toBeNull()
        ->and($out['vault_document_id'])->toBe($doc->id)
        ->and($out['mime_type'])->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('rejects a vault_excel with no document id', function () {
    // No vault needed: the null-guard fires before any vault lookup.
    shBuildFor('vault_excel', null, null);
})->throws(ValidationException::class);
