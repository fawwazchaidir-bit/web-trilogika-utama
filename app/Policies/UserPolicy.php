<?php

namespace App\Policies;

use App\Models\User;

/**
 * Kebijakan pengelolaan akun.
 *
 * Prinsipnya: super-admin mengelola semua akun (dengan pengaman), admin biasa hanya boleh
 * menyunting akun alumni/guest. Aksi yang memengaruhi akses staf (tambah, suspend, ubah role,
 * hapus, undangan) hanya untuk super-admin. Pengaman "super-admin aktif terakhir" ada di sini
 * (penolakan dini, 403) dan diulang di UserController di dalam transaksi dengan locking read, yang
 * menjadi penjaga sebenarnya saat dua permintaan serentak: pembacaan di sini tidak terkunci, jadi
 * dua permintaan bisa sama-sama lolos policy (lihat User::kuerySuperAdminAktifTerkunci).
 */
class UserPolicy
{
    /** Membuat user baru (dan mengirim undangan): hanya super-admin. */
    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    /**
     * Melihat/menyunting nama dan email: super-admin boleh semua. Admin biasa hanya boleh
     * menyunting akun non-staf (alumni/guest), tidak termasuk akun admin/super-admin
     * lain maupun dirinya sendiri.
     */
    public function update(User $actor, User $target): bool
    {
        if ($actor->hasRole('super-admin')) {
            return true;
        }

        return $actor->hasRole('admin') && ! $target->hasAnyRole(User::STAFF_ROLES);
    }

    /**
     * Menghapus permanen: hanya super-admin; tidak boleh diri sendiri dan tidak boleh
     * super-admin aktif terakhir. (Aturan "tidak punya data transaksi" ada di controller.)
     */
    public function delete(User $actor, User $target): bool
    {
        if ($actor->is($target) || ! $actor->hasRole('super-admin')) {
            return false;
        }

        return ! $target->isLastActiveSuperAdmin();
    }

    /** Suspend akun: hanya super-admin, bukan diri sendiri, bukan super-admin aktif terakhir. */
    public function suspend(User $actor, User $target): bool
    {
        if ($actor->is($target) || ! $actor->hasRole('super-admin')) {
            return false;
        }

        return ! $target->isLastActiveSuperAdmin();
    }

    /** Mengaktifkan kembali akun ter-suspend: hanya super-admin. */
    public function activate(User $actor, User $target): bool
    {
        return $actor->hasRole('super-admin') && ! $actor->is($target);
    }

    /** Kirim ulang undangan / salin link undangan: hanya super-admin. */
    public function invite(User $actor, User $target): bool
    {
        return $actor->hasRole('super-admin');
    }

    /** Mengubah role: hanya super-admin, bukan diri sendiri, bukan super-admin aktif terakhir. */
    public function changeRole(User $actor, User $target): bool
    {
        if ($actor->is($target) || ! $actor->hasRole('super-admin')) {
            return false;
        }

        return ! $target->isLastActiveSuperAdmin();
    }

    /**
     * Mengirim link reset password: super-admin untuk semua akun; admin biasa hanya untuk
     * akun non-staf (alumni/guest). Admin tidak pernah membuat atau melihat password.
     */
    public function resetPassword(User $actor, User $target): bool
    {
        if ($actor->hasRole('super-admin')) {
            return true;
        }

        return $actor->hasRole('admin') && ! $target->hasAnyRole(User::STAFF_ROLES);
    }
}
