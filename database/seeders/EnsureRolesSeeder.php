<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class EnsureRolesSeeder extends Seeder
{
    public function run(): void
    {
        $roles = ['admin', 'super-admin', 'guest', 'alumni'];
        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role]);
        }
        $this->command->info('Ensured roles exist: ' . implode(', ', $roles));
    }
}
