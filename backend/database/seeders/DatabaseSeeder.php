<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $superAdminEmail = config('pos.super_admin_email');
        if (! config('pos.super_admin_password')) {
            throw new \LogicException('Atur POS_SUPER_ADMIN_PASSWORD di .env sebelum menjalankan seeder.');
        }

        User::query()->updateOrCreate(['email' => $superAdminEmail], [
            'name' => config('pos.super_admin_name'),
            'password' => config('pos.super_admin_password'),
            'role' => 'super_admin',
        ]);

        foreach (['IQNETSPORT', 'StreetRun', 'Courtline', 'SchoolPro'] as $name) {
            DB::table('iqnet_brands')->updateOrInsert(['name' => $name], ['updated_at' => now(), 'created_at' => now()]);
        }
        DB::table('iqnet_suppliers')->updateOrInsert(['name' => 'Distributor Sepatu Nusantara'], [
            'phone' => '021-555-0182', 'updated_at' => now(), 'created_at' => now(),
        ]);
    }
}
