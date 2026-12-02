<?php

use Spatie\Permission\Models\Role;

require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$roles = Role::all();

if ($roles->isEmpty()) {
    echo "No roles found.\n";
} else {
    foreach ($roles as $role) {
        echo "Role: {$role->name}, Guard: {$role->guard_name}\n";
    }
}
