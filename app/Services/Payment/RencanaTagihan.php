<?php

namespace App\Services\Payment;

use Illuminate\Support\Carbon;

/**
 * Hasil TagihanResolver untuk satu pesanan lama: berapa total_tagihan-nya, masuk kategori backfill yang mana, dan baris
 * pembayaran apa yang akan dibuat (belum ditulis; dry-run hanya membaca objek ini).
 */
final class RencanaTagihan
{
    /**
     * @param  'dp'|'penuh'  $jenisAwal  pesanan ini semula DP atau pembayaran penuh (dipakai saat total_dibayar kembali 0)
     * @param  list<array{jenis: string, nominal: int, dibayar_at: Carbon, perlu_rekonsiliasi: bool, catatan: string}>  $baris
     */
    public function __construct(
        public readonly int $totalTagihan,
        public readonly string $kategori,
        public readonly string $jenisAwal,
        public readonly array $baris = [],
    ) {}

    public function totalNominalBaris(): int
    {
        return array_sum(array_column($this->baris, 'nominal'));
    }

    public function adaPerluRekonsiliasi(): bool
    {
        return in_array(true, array_column($this->baris, 'perlu_rekonsiliasi'), true);
    }
}
