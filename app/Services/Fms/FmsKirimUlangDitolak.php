<?php

namespace App\Services\Fms;

use RuntimeException;

/**
 * Permintaan "Kirim ulang" tidak dapat dijalankan (status baris tidak mengizinkan, pesanan atau buku sumber hilang, atau
 * data yang dibangun ulang masih tidak sah). Pesannya berbahasa Indonesia, tanpa data pribadi, dan aman ditampilkan ke
 * admin apa adanya.
 */
final class FmsKirimUlangDitolak extends RuntimeException {}
