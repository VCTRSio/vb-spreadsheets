<?php

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\LinkTargetController;
use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\RecordAdminController;
use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\RecordController;

// ── Session-authed /api/v1/spreadsheets/* (extracted-plugin browser surface) ────
// The extracted plugin delivers its React via client-fetch only (it leaves the core
// Vite build), so the former Inertia GET / + GET /manage pages are gone; the ESM UI
// reads/writes exclusively through this canonical ApiResponse surface. Auth is the
// host `session-api` group (Sanctum SPA cookie + tenant context + the RLS tenant GUC).
Route::middleware(['web', 'session-api'])->prefix('api/v1/spreadsheets')->name('spreadsheets.api.')->group(function () {
    // Reads — the viewer + manage list share one records feed; the vault picker is
    // its own manage-gated read (empty when the sibling vault plugin is disabled).
    Route::get('/records', [RecordController::class, 'index'])
        ->middleware('can:spreadsheets.view.rooftop')->name('records.index');
    Route::get('/vault-documents', [RecordController::class, 'vaultDocuments'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('vault-documents');

    Route::post('/reorder', [RecordController::class, 'reorder'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('reorder');

    Route::post('/records', [RecordController::class, 'store'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('records.store');
    Route::put('/records/{id}', [RecordController::class, 'update'])
        ->middleware('can:spreadsheets.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.update');
    Route::delete('/records/{id}', [RecordController::class, 'destroy'])
        ->middleware('can:spreadsheets.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.destroy');

    // Auth-gated download: 302 → a short-lived signed ObjectStore URL for the
    // record's backing vault document. Stays a redirect (NOT an enveloped body);
    // the ESM UI navigates to it directly (same-origin GET carries the session cookie).
    Route::get('/records/{id}/download', [RecordController::class, 'download'])
        ->middleware('can:spreadsheets.view.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.download');

    // Admin lifecycle — plugin's own JSON admin base (Gotcha #17); enveloped, not back().
    Route::put('/records/{id}/admin', [RecordAdminController::class, 'update'])
        ->middleware('can:spreadsheets.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.admin.update');
    Route::delete('/records/{id}/admin', [RecordAdminController::class, 'softDelete'])
        ->middleware('can:spreadsheets.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.admin.softDelete');
    Route::post('/records/{id}/admin/restore', [RecordAdminController::class, 'restore'])
        ->middleware('can:spreadsheets.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.admin.restore');

    // Cross-plugin link targets (optional seams — empty when the sibling is disabled).
    Route::get('/link-targets/inventory', [LinkTargetController::class, 'inventory'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('link-targets.inventory');
    Route::get('/link-targets/staff', [LinkTargetController::class, 'staff'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('link-targets.staff');
    Route::post('/records/{id}/links', [LinkTargetController::class, 'attach'])
        ->middleware('can:spreadsheets.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.links.attach');
    Route::delete('/records/{id}/links', [LinkTargetController::class, 'detach'])
        ->middleware('can:spreadsheets.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.links.detach');
});
