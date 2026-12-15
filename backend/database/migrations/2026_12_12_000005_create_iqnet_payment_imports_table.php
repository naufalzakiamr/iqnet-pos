<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iqnet_payment_imports', function (Blueprint $table) {
            $table->id();
            $table->string('excel_path')->nullable();
            $table->string('excel_name')->nullable();
            $table->string('pdf_path')->nullable();
            $table->string('pdf_name')->nullable();
            $table->unsignedInteger('payments_count')->default(0);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('iqnet_payments', function (Blueprint $table) {
            $table->string('brand_name')->nullable()->after('method');
            $table->foreignId('import_id')->nullable()->after('brand_name')
                ->constrained('iqnet_payment_imports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iqnet_payments', function (Blueprint $table) {
            $table->dropForeign(['import_id']);
            $table->dropColumn(['import_id', 'brand_name']);
        });

        Schema::dropIfExists('iqnet_payment_imports');
    }
};