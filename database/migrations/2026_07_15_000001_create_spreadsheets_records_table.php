<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * spreadsheets_records — matches docker/postgres/init/01-schema.sql column-for-column.
 *
 * Sanctioned divergence: tenant_type native pg enum → string (the RLS predicate casts
 * (tenant_type)::text, so it is enum/string agnostic). The composite-tenant FK is not
 * reproduced (plain uuid) — RLS, not the FK, enforces isolation.
 *
 * Fail-closed tenant RLS is reproduced verbatim from core's enforce_real_rls: the
 * baseline schema carries a FAIL-OPEN policy (admits all rows when the GUC is unset,
 * no FORCE), and a clean external install is NEVER swept by that core migration — so
 * skipping RLS here would leave the table wide open under app_user. We therefore
 * unconditionally (NOT behind the hasTable guard) drop the baseline policy and apply
 * the fail-closed policy + FORCE on every substrate. See extraction playbook Gotcha #7.
 */
return new class extends Migration
{
    private const T = 'spreadsheets_records';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->text('name');
                $t->text('description')->nullable();
                $t->text('category')->nullable();
                $t->text('source_type');
                $t->text('embed_url')->nullable();
                $t->text('external_url')->nullable();
                $t->uuid('vault_document_id')->nullable();
                $t->text('mime_type')->nullable();
                $t->integer('display_order')->default(0);
                $t->uuid('created_by');
                $t->timestampsTz(); // created_at/updated_at default now() supplied by Eloquent
                $t->timestampTz('deleted_at')->nullable();
                $t->uuid('deleted_by_id')->nullable();
                $t->text('delete_reason')->nullable();
                $t->timestampTz('edited_at')->nullable();
                $t->uuid('edited_by_id')->nullable();
                $t->integer('edit_count')->default(0);

                // Full btree indexes (explicit names to match 01-schema.sql).
                $t->index(['tenant_type', 'tenant_id', 'source_type'], 'spreadsheets_records_source_idx');
                $t->index(['tenant_type', 'tenant_id', 'display_order'], 'spreadsheets_records_tenant_idx');
            });

            // Partial index (Blueprint can't express WHERE) — raw, matching the dump.
            DB::statement('CREATE INDEX idx_spreadsheets_records_active ON public.spreadsheets_records USING btree (tenant_type, tenant_id) WHERE deleted_at IS NULL');
        }

        $this->applyRls();
    }

    private function applyRls(): void
    {
        $t = self::T;

        // Copied byte-for-byte from core enforce_real_rls::failClosedPredicate().
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;

        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");

        // Runtime grant for the non-superuser app_user role (guarded so bare dev DBs
        // without the role don't error).
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);
    }

    public function down(): void
    {
        $t = self::T;
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists(self::T);
    }
};
