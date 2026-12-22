<?php

/**
 * Dimuat lewat auto_prepend_file oleh JadwalSubproses (PHP tanpa proc_open). Di lingkungan pengembangan, autoload Composer
 * memuat nunomaduro/collision, yang lewat phpunit memanggil proc_open (git describe) saat berkas autoload-nya dimuat.
 * Penanda ini membuat Composer melewati berkas itu. Produksi memakai composer install --no-dev, jadi tidak memuatnya
 * dan tidak membutuhkan penanda ini; kode aplikasi tidak disentuh.
 */
$GLOBALS['__composer_autoload_files']['a1cfe24d14977df6878b9bf804af2d1c'] = true;
