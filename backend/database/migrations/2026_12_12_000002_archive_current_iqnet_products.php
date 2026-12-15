<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('iqnet_products')) {
            return;
        }

        $products = DB::table('iqnet_products')->get(['id', 'stock']);
        if ($products->isEmpty()) {
            return;
        }

        $superAdminId = User::query()
            ->whereRaw('LOWER(email) = ?', [config('pos.super_admin_email')])
            ->value('id');
        if (! $superAdminId && $products->contains(fn ($product) => (int) $product->stock !== 0)) {
            throw new RuntimeException('Tidak dapat mengarsipkan stok tanpa akun Super Admin untuk mencatat riwayat stok.');
        }

        DB::transaction(function () use ($products, $superAdminId) {
            foreach ($products as $product) {
                $stock = (int) $product->stock;
                if ($stock !== 0) {
                    DB::table('iqnet_stock_movements')->insert([
                        'product_id' => $product->id,
                        'user_id' => $superAdminId,
                        'type' => 'Penyesuaian',
                        'quantity' => -$stock,
                        'stock_before' => $stock,
                        'stock_after' => 0,
                        'note' => 'Pengarsipan seluruh barang',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('iqnet_products')->where('id', $product->id)->update([
                    'active' => false,
                    'stock' => 0,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Archived products and their stock history are intentionally not restored.
    }
};
