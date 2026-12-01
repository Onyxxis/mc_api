<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('day_closures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->date('business_date');
            $t->string('scope', 10);                               // employee | shop
            $t->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('scope_key', 60);                           // "shop" ou "user:<uuid>"
            $t->string('status', 10)->default('closed');           // closed | reopened
            $t->foreignUuid('closed_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('closed_at');
            $t->foreignUuid('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reopened_at')->nullable();
            $t->timestamps();
            $t->unique(['shop_id', 'business_date', 'scope_key']);
        });

        Schema::create('closure_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->date('business_date');
            $t->string('scope', 10);
            $t->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('action', 10);                              // close | reopen
            $t->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $t->json('snapshot')->nullable();                      // totaux au moment de l'action
            $t->timestamp('created_at');
            $t->index(['shop_id', 'business_date']);
        });

        Schema::create('change_log', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->nullable()->constrained('shops')->restrictOnDelete();
            $t->string('entity_type', 30);
            $t->uuid('entity_id');
            $t->string('action', 20);                              // create | update | cancel | ...
            $t->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('reason', 500)->nullable();
            $t->timestamp('created_at');
            $t->index(['entity_type', 'entity_id']);
            $t->index(['shop_id', 'created_at']);
        });

        Schema::create('sync_pending_operations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $t->uuid('op_id');                                     // identifiant d'opération client
            $t->string('type', 20);                                // sale.create | transfer.create
            $t->json('payload');
            $t->date('business_date');
            $t->string('status', 12)->default('pending');          // pending | accepted | rejected
            $t->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('resolution_note', 500)->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->unique(['shop_id', 'op_id']);
            $t->index(['shop_id', 'status']);
        });

        Schema::create('security_events', function (Blueprint $t) {
            $t->id();
            $t->uuid('user_id')->nullable();
            $t->uuid('shop_id')->nullable();
            $t->string('event', 60);
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->json('meta')->nullable();                          // jamais de secret ni de mot de passe
            $t->timestamp('created_at');
            $t->index(['event', 'created_at']);
            $t->index('user_id');
        });

        Schema::create('admin_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->uuid('actor_id');
            $t->string('action', 60);
            $t->string('target_type', 30)->nullable();
            $t->uuid('target_id')->nullable();
            $t->string('reason', 500)->nullable();
            $t->json('meta')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestamp('created_at');
            $t->index(['actor_id', 'created_at']);
        });

        $this->hardenPostgres();
    }

    /** Protections propres à PostgreSQL (ignorées avec SQLite pour les tests). */
    private function hardenPostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Journaux en ajout seul : toute modification ou suppression est refusée.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION forbid_log_mutation() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'Les journaux sont en ajout seul (table %).', TG_TABLE_NAME;
END;
$$ LANGUAGE plpgsql;
SQL);
        foreach (['security_events', 'admin_audit_logs', 'closure_events', 'change_log'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION forbid_log_mutation()");
        }

        // Contrôles d'intégrité supplémentaires.
        DB::unprepared("ALTER TABLE users ADD CONSTRAINT users_identifier_chk CHECK (phone IS NOT NULL OR email IS NOT NULL)");
        DB::unprepared("ALTER TABLE users ADD CONSTRAINT users_role_chk CHECK (role IN ('superadmin','owner','employee'))");
        DB::unprepared("ALTER TABLE users ADD CONSTRAINT users_shop_chk CHECK ((role = 'superadmin' AND shop_id IS NULL) OR (role <> 'superadmin' AND shop_id IS NOT NULL))");
        DB::unprepared("ALTER TABLE sales ADD CONSTRAINT sales_nonneg_chk CHECK (quantity >= 0 AND unit_price >= 0 AND amount >= 0)");
        DB::unprepared("ALTER TABLE transfers ADD CONSTRAINT transfers_amount_chk CHECK (amount > 0)");
        DB::unprepared("ALTER TABLE products ADD CONSTRAINT products_price_chk CHECK (unit_price >= 0)");

        // Défense en profondeur : RLS activée sans aucune politique pour les rôles clients
        // (API Data de Supabase). Laravel se connecte avec le rôle propriétaire des tables.
        $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");
        foreach ($tables as $row) {
            DB::unprepared('ALTER TABLE "'.$row->tablename.'" ENABLE ROW LEVEL SECURITY');
            DB::unprepared(<<<SQL
DO \$\$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
    EXECUTE 'REVOKE ALL ON TABLE "{$row->tablename}" FROM anon';
  END IF;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
    EXECUTE 'REVOKE ALL ON TABLE "{$row->tablename}" FROM authenticated';
  END IF;
END \$\$;
SQL);
        }
    }

    public function down(): void
    {
        foreach (['admin_audit_logs', 'security_events', 'sync_pending_operations', 'change_log', 'closure_events', 'day_closures'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
