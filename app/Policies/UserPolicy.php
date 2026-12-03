<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * Membuat user baru: hanya super-admin.
     */
    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    /**
     * Melihat/mengubah data user: super-admin boleh semua,
     * admin biasa tidak boleh menyentuh akun super-admin.
     */
    public function update(User $actor, User $target): bool
    {
        if ($actor->hasRole('super-admin')) {
            return true;
        }

        return $actor->hasRole('admin') && ! $target->hasRole('super-admin');
    }

    /**
     * Menghapus user:
     * - tidak boleh menghapus diri sendiri;
     * - akun super-admin hanya boleh dihapus oleh super-admin lain;
     * - akun lain boleh dihapus admin atau super-admin.
     */
    public function delete(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return false;
        }

        if ($target->hasRole('super-admin')) {
            return $actor->hasRole('super-admin');
        }

        return $actor->hasAnyRole(['admin', 'super-admin']);
    }
}
