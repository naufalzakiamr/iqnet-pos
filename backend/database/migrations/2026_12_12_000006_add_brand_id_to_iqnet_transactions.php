<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iqnet_transactions', function (Blueprint $table) {
            $table->foreignId('brand_id')->nullable()->after('supplier_id')
                ->constrained('iqnet_brands')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iqnet_transactions', function (Blueprint $table) {
            $table->dropForeign(['brand_id']);
            $table->dropColumn('brand_id');
        });
    }
};
