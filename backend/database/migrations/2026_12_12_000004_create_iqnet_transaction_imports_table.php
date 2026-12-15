<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iqnet_transaction_imports', function (Blueprint $table) {
            $table->id();
            $table->string('excel_path')->nullable();
            $table->string('excel_name')->nullable();
            $table->string('pdf_path')->nullable();
            $table->string('pdf_name')->nullable();
            $table->unsignedInteger('transactions_count')->default(0);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('iqnet_transactions', function (Blueprint $table) {
            $table->foreignId('import_id')->nullable()->after('user_id')
                ->constrained('iqnet_transaction_imports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iqnet_transactions', function (Blueprint $table) {
            $table->dropForeign(['import_id']);
            $table->dropColumn('import_id');
        });

        Schema::dropIfExists('iqnet_transaction_imports');
    }
};
