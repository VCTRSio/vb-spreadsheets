<?php

namespace Vctrs\Plugins\VbSpreadsheets;

use App\Audit\AuditableRegistry;
use App\Plugins\Contracts\PluginModule;
use App\Plugins\PluginManifest;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

class SpreadsheetsServiceProvider implements PluginModule
{
    public function __construct(private readonly PluginManifest $manifest, private readonly string $dir) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        AuditableRegistry::register(SpreadsheetRecord::class);
        Route::group([], $this->dir.'/src/routes.php');
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [
            'spreadsheets.connectedCount' => [
                'spreadsheets.view.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Connected spreadsheets',
                        'value' => SpreadsheetRecord::query()->whereNull('deleted_at')->count(),
                    ],
                ],
            ],
        ];
    }

    public function permissions(): array
    {
        return [];
    }
}
