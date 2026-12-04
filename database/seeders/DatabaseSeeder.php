<?php

namespace Database\Seeders;

use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $viewerRole = Role::firstOrCreate(['name' => 'viewer', 'guard_name' => 'web']);

        if (app()->environment(['local', 'testing'])) {
            $admin = User::factory()->create([
                'name' => 'Viewer Admin',
                'email' => 'admin@gmail.com',
                'password' => bcrypt('admin'),
            ]);
            $admin->syncRoles([$viewerRole]);

            User::factory()->create([
                'name' => 'Muhshi',
                'email' => 'amuhshi@gmail.com',
                'password' => bcrypt('muhshi'),
            ]);
            User::factory()->create([
                'name' => 'Masykuri Zaen',
                'email' => 'zaen@gmail.com',
                'password' => bcrypt('zaen'),
            ]);
        } else {
            $legacyAdmin = User::where('email', 'admin@gmail.com')->first();
            if ($legacyAdmin) {
                $legacyAdmin->syncRoles([$viewerRole]);
            }
        }

        foreach (['abdul.muhshi@bps.go.id', 'muammal.adib@bps.go.id'] as $superAdminEmail) {
            $pegawaiAdmin = User::where('email', $superAdminEmail)->first();
            if ($pegawaiAdmin) {
                $pegawaiAdmin->assignRole($superAdminRole);
            }
        }

        $this->call(OfficeSeeder::class);
        $this->call(ShiftSeeder::class);
        $this->call(EmployeeSeeder::class);
    }
}
