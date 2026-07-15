<?php

declare(strict_types=1);

/**
 * Shared bootstrap for the Spreadsheets test suite.
 *
 * The plugin is mounted read-only at env SH_SRC (default /sh-src) inside the app
 * container; only the plugin's tests/ dir is synced into the worktree. So the
 * plugin's own classes are NOT on Composer's autoload map. This file:
 *
 *   - registers a PSR-4 autoloader mapping Vctrs\Plugins\VbSpreadsheets\ → SH_SRC/src
 *     (for unit tests that reference plugin classes without installing it);
 *   - provides shRunMigrations() to create the plugin table directly (unit tests);
 *   - provides shBindTenant() to bind a TenantContext;
 *   - provides shInstallSignedAndBoot() — the proven signed-install → refresh →
 *     explicit-migrate → bootProviders sequence used by feature tests;
 *   - provides shVaultAvailable() — the vault-sibling gate (Gotcha #10): the
 *     standalone harness installs vb-spreadsheets ALONE, so the vault_excel paths
 *     cannot be exercised here and their tests skip. A future combined-integration
 *     harness sets SH_VAULT=1 to run them.
 *
 * Every function is guarded so requiring this file from multiple test files is safe.
 */

use App\Plugins\ArtifactSigning;
use App\Plugins\PluginInstaller;
use App\Plugins\PluginManager;
use App\Plugins\PluginMigrator;
use App\Support\TenantContext;

if (! function_exists('shSrc')) {
    function shSrc(): string
    {
        return getenv('SH_SRC') ?: '/sh-src';
    }
}

// ── PSR-4 autoloader for the mounted plugin src (idempotent) ────────────────────
if (! defined('SH_AUTOLOAD_REGISTERED')) {
    define('SH_AUTOLOAD_REGISTERED', true);

    spl_autoload_register(static function (string $class): void {
        $prefix = 'Vctrs\\Plugins\\VbSpreadsheets\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $rel = substr($class, strlen($prefix));
        $file = shSrc().'/src/'.str_replace('\\', '/', $rel).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

if (! function_exists('shRunMigrations')) {
    /**
     * Run the plugin's migration files directly (idempotent — the create short-
     * circuits when its table already exists, and the RLS block re-applies on every
     * substrate). Used by unit tests that exercise the table without a full install.
     */
    function shRunMigrations(): void
    {
        $dir = shSrc().'/database/migrations';
        foreach (glob($dir.'/*.php') ?: [] as $path) {
            $migration = require $path; // returns the anonymous Migration instance
            $migration->up();
        }
    }
}

if (! function_exists('shBindTenant')) {
    /**
     * Bind (and return) a TenantContext for the given user in PLUGIN_TEST_TENANT.
     */
    function shBindTenant(string $userId, string $tenantId = PLUGIN_TEST_TENANT, string $type = 'rooftop'): TenantContext
    {
        // Empty traceId (matching the in-plugin test convention): the AuditObserver
        // then mints a fresh uuid per write, so multiple writes to the same
        // resource in one test don't collide on the audit_events unique key.
        $ctx = new TenantContext($userId, $type, $tenantId, '');
        app()->instance(TenantContext::class, $ctx);

        return $ctx;
    }
}

if (! function_exists('shVaultAvailable')) {
    /**
     * Whether the sibling vault plugin is available for the vault_excel-path tests.
     *
     * The standalone harness installs vb-spreadsheets ALONE — the vault plugin is
     * not enabled — so those tests skip here and their coverage is recorded as a
     * gap (extraction playbook Gotcha #10). vault STAYS in-tree in production, where
     * VaultDocumentResolver resolves the vault models in-process; a future combined-
     * integration harness sets SH_VAULT=1 to exercise the vault_excel paths.
     */
    function shVaultAvailable(): bool
    {
        return (bool) getenv('SH_VAULT')
            && class_exists(\Vctrs\Plugins\Vault\Models\Document::class);
    }
}

if (! function_exists('shZip')) {
    /**
     * Recursively zip the mounted plugin source (manifest + src/ + database/ +
     * dist/) and return the temp ZIP path. Mirrors the shipping artifact the
     * installer expects (the filter must agree with build-zip.sh — Gotcha #6).
     */
    function shZip(?string $srcDir = null): string
    {
        $srcDir = rtrim($srcDir ?? shSrc(), '/');
        $zipPath = tempnam(sys_get_temp_dir(), 'sh-zip-').'.zip';

        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $file) {
            $rel = ltrim(str_replace($srcDir, '', $file->getPathname()), '/');
            if (! preg_match('#^(manifest\.json|src/|database/|dist/)#', $rel)) {
                continue; // ship only what install + runtime need
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($rel);
            } else {
                $zip->addFile($file->getPathname(), $rel);
            }
        }
        $zip->close();

        return $zipPath;
    }
}

if (! function_exists('shInstallSignedAndBoot')) {
    /**
     * Install the plugin from a freshly-signed ZIP (real VCTRS key from env),
     * then boot it so its routes/widgets/tables are live.
     *
     * CORE GAP (documented, not patched): PluginInstaller::installFromZip() runs
     * plugin migrations BEFORE PluginManager::refresh(), and PluginManager is a
     * boot-discovered singleton, so the uploaded plugin's migrations are silently
     * skipped at install time. We therefore refresh() the manager, run the plugin
     * migrations explicitly via PluginMigrator, then bootProviders() to execute the
     * plugin's register() (routes).
     */
    function shInstallSignedAndBoot(TenantContext $ctx): void
    {
        $priv = getenv('SH_PRIV');
        $pub = getenv('SH_PUB');

        config()->set('plugins.registry_pubkey', $pub);
        config()->set('plugins.require_signature', true);

        // Each install extracts the plugin to storage/app/plugins/<slug> — a
        // NON-transactional on-disk write that survives the test's DB rollback.
        // Remove any leftover dir and force a rescan so every test installs clean.
        \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/plugins/vb-spreadsheets'));
        app(PluginManager::class)->refresh();

        $zip = shZip();
        $sig = ArtifactSigning::signBytes((string) file_get_contents($zip), (string) $priv);

        try {
            app(PluginInstaller::class)->installFromZip($zip, $ctx, $sig, null);
        } finally {
            @unlink($zip);
        }

        $mgr = app(PluginManager::class);
        $mgr->refresh();
        app(PluginMigrator::class)->migrate('vb-spreadsheets');
        $mgr->bootProviders();
    }
}

if (! function_exists('shFeatureUser')) {
    /**
     * Feature-test setup: create a rooftop_owner in PLUGIN_TEST_TENANT (which grants
     * the spreadsheets.* permissions), bind its context, and install+boot the signed
     * plugin so its routes/table are live. Returns the user for actingAs().
     *
     * @param  list<string>  $overrides  membership permission overrides
     */
    function shFeatureUser(array $overrides = []): \App\Models\User
    {
        $user = pluginTestUser('rooftop_owner', $overrides);
        $ctx = shBindTenant($user->id);
        shInstallSignedAndBoot($ctx);

        return $user;
    }
}
