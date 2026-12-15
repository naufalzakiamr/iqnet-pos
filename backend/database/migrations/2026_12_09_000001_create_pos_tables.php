<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('iqnet_brands')) {
            Schema::create('iqnet_brands', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('iqnet_products')) {
            Schema::create('iqnet_products', function (Blueprint $table) {
                $table->id();
                $table->string('sku')->unique();
                $table->string('name');
                $table->foreignId('brand_id')->nullable()->constrained('iqnet_brands')->nullOnDelete();
                $table->string('category')->default('Umum');
                $table->decimal('purchase_price', 14, 2)->default(0);
                $table->decimal('selling_price', 14, 2)->default(0);
                $table->integer('stock')->default(0);
                $table->unsignedInteger('minimum_stock')->default(5);
                $table->string('unit')->default('pcs');
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('iqnet_suppliers')) {
            Schema::create('iqnet_suppliers', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->string('phone')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('iqnet_transactions')) {
            Schema::create('iqnet_transactions', function (Blueprint $table) {
                $table->id();
                $table->string('type');
                $table->string('invoice_number')->unique();
                $table->date('transaction_date');
                $table->foreignId('supplier_id')->nullable()->constrained('iqnet_suppliers')->nullOnDelete();
                $table->string('customer_name')->nullable();
                $table->string('payment_method')->nullable();
                $table->decimal('total', 14, 2);
                $table->decimal('amount_paid', 14, 2)->default(0);
                $table->string('status')->default('Belum Lunas');
                $table->boolean('cancelled')->default(false);
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['type', 'transaction_date']);
            });
        }

        if (! Schema::hasTable('iqnet_transaction_items')) {
            Schema::create('iqnet_transaction_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('transaction_id')->constrained('iqnet_transactions')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('iqnet_products')->restrictOnDelete();
                $table->string('product_name');
                $table->string('brand_name')->nullable();
                $table->unsignedInteger('quantity');
                $table->decimal('unit_price', 14, 2);
                $table->decimal('subtotal', 14, 2);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('iqnet_payments')) {
            Schema::create('iqnet_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('transaction_id')->constrained('iqnet_transactions')->cascadeOnDelete();
                $table->decimal('amount', 14, 2);
                $table->date('payment_date');
                $table->string('method')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('iqnet_stock_movements')) {
            Schema::create('iqnet_stock_movements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('iqnet_products')->restrictOnDelete();
                $table->foreignId('transaction_id')->nullable()->constrained('iqnet_transactions')->nullOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('type');
                $table->integer('quantity');
                $table->integer('stock_before');
                $table->integer('stock_after');
                $table->string('note')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('iqnet_stock_movements');
        Schema::dropIfExists('iqnet_payments');
        Schema::dropIfExists('iqnet_transaction_items');
        Schema::dropIfExists('iqnet_transactions');
        Schema::dropIfExists('iqnet_suppliers');
        Schema::dropIfExists('iqnet_products');
        Schema::dropIfExists('iqnet_brands');
    }
};
