<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Surat gagal dipublish karena sebab yang sudah dipahami (mis. nomor bentrok, sudah terbit).
 * Pesannya sengaja aman dan informatif untuk admin (tanpa SQL/path), jadi controller boleh
 * menampilkannya apa adanya. Exception lain tetap dijawab dengan pesan umum.
 */
class SuratGagalDipublishException extends RuntimeException {}
