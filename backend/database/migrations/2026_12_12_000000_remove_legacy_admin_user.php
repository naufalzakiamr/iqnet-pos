<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Models\User;

return new class extends Migration
{
    public function up(): void
    {
        $email = config('pos.legacy_admin_email');
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user) {
            return;
        }

        $hasTransactions = Schema::hasTable('iqnet_transactions')
            && DB::table('iqnet_transactions')->where('user_id', $user->id)->exists();
        $hasStockMovements = Schema::hasTable('iqnet_stock_movements')
            && DB::table('iqnet_stock_movements')->where('user_id', $user->id)->exists();

        if ($hasTransactions || $hasStockMovements) {
            Log::warning('Akun User Admin bawaan tidak dihapus karena masih memiliki riwayat transaksi atau stok.');

            return;
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        $user->delete();
    }

    public function down(): void
    {
        // The deleted account cannot be recreated without its original credentials.
    }
};
