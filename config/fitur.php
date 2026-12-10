<?php

return [

    /*
    | Alur APL (isian peserta dan admin Sertifikasi) di web utama.
    | Sumber kebenaran data APL adalah aplikasi LSP, jadi default MATI: rutenya
    | menjawab 404 dan menunya disembunyikan. Data lama tetap tersimpan.
    | Nyalakan sementara (MODUL_APL_AKTIF=true) hanya untuk memeriksa/mengekspor data lama.
    | Skema dan Unit Kompetensi tidak termasuk: dipakai penerbitan sertifikat.
    */
    'modul_apl' => (bool) env('MODUL_APL_AKTIF', false),

];
