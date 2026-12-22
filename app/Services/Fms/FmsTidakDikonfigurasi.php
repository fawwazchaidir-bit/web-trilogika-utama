<?php

namespace App\Services\Fms;

use RuntimeException;

/**
 * FmsClient diminta dibuat padahal konfigurasi FMS belum lengkap (FmsKonfigurasi::kekurangan() tidak kosong).
 * Pesannya hanya menyebut NAMA kunci env, tidak pernah nilainya. Pemanggil yang benar memeriksa FmsKonfigurasi::aktif()
 * lebih dulu, jadi pengecualian ini berarti ada jalur yang lupa memeriksa.
 */
final class FmsTidakDikonfigurasi extends RuntimeException {}
