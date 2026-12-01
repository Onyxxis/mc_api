<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->string('name', 80);
            $t->timestamps();
            $t->unique(['shop_id', 'name']);
        });

        Schema::create('products', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->foreignUuid('category_id')->nullable()->constrained('product_categories')->nullOnDelete();
            $t->string('name', 120);
            $t->decimal('unit_price', 15, 4);
            $t->string('photo_path')->nullable();                  // stockage privé, jamais public
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['shop_id', 'id']);                         // cible des clés étrangères composites
            $t->index(['shop_id', 'is_active']);
        });

        Schema::create('sales', function (Blueprint $t) {
            $t->uuid('id')->primary();                             // généré par le client (idempotence)
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $t->uuid('product_id')->nullable();
            $t->string('label', 120);                              // libellé figé au moment de la vente
            $t->decimal('quantity', 15, 3);
            $t->decimal('unit_price', 15, 4);                      // prix historique figé
            $t->decimal('amount', 15, 2);
            $t->date('sale_date');
            $t->string('kind', 12)->default('detailed');           // detailed | undetailed
            $t->string('source', 12)->default('manual');           // manual | calculator | recap
            $t->string('status', 12)->default('valid');            // valid | cancelled
            $t->string('note', 500)->nullable();
            $t->timestamp('recorded_at');                          // heure saisie sur l'appareil
            $t->timestamp('received_at');                          // heure serveur (référence fiable)
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('cancel_reason', 500)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->index(['shop_id', 'sale_date', 'status']);
            $t->index(['shop_id', 'user_id', 'sale_date']);
            $t->index(['shop_id', 'product_id', 'sale_date']);
        });

        Schema::create('daily_product_recaps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $t->uuid('product_id');
            $t->date('sale_date');
            $t->string('mode', 10);                                // quantity | amount
            $t->decimal('declared_quantity', 15, 3)->nullable();
            $t->decimal('declared_amount', 15, 2);
            $t->decimal('detailed_amount', 15, 2);                 // cumul détaillé au moment du récapitulatif
            $t->decimal('undetailed_amount', 15, 2);
            $t->boolean('discrepancy')->default(false);
            $t->uuid('undetailed_sale_id')->nullable();
            $t->timestamps();
            $t->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->unique(['shop_id', 'user_id', 'product_id', 'sale_date']);
        });

        Schema::create('transfer_types', function (Blueprint $t) {
            $t->string('code', 30)->primary();                     // send | withdraw | deposit ...
            $t->string('label', 80);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
        });

        Schema::create('operators', function (Blueprint $t) {
            $t->string('code', 30)->primary();
            $t->string('label', 80);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
        });

        Schema::create('transfers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shop_id')->constrained('shops')->restrictOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $t->string('type_code', 30);
            $t->string('beneficiary_phone', 20);
            $t->string('beneficiary_name', 120)->nullable();
            $t->string('operator_code', 30)->nullable();
            $t->decimal('amount', 15, 2);
            $t->timestamp('transfer_at');
            $t->date('business_date');                             // jour local de la boutique
            $t->string('status', 12)->default('valid');
            $t->string('note', 500)->nullable();
            $t->timestamp('recorded_at');
            $t->timestamp('received_at');
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('cancel_reason', 500)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->foreign('type_code')->references('code')->on('transfer_types');
            $t->foreign('operator_code')->references('code')->on('operators');
            $t->index(['shop_id', 'business_date', 'status']);
            $t->index(['shop_id', 'user_id', 'business_date']);
            $t->index(['shop_id', 'beneficiary_phone']);
        });
    }

    public function down(): void
    {
        foreach (['transfers', 'operators', 'transfer_types', 'daily_product_recaps', 'sales', 'products', 'product_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
