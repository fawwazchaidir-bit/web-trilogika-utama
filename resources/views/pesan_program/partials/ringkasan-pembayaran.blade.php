{{--
    Ringkasan tagihan satu pesanan: Total tagihan, Total dibayar, Sisa tagihan (merah bila masih ada dan pesanan masih
    berjalan; netral dan berlabel "tidak ditagih" untuk pesanan canceled, karena sisa itu bukan piutang: Piutang DP dan
    filter "Ada sisa tagihan" memang mengecualikan canceled).
    Variabel: $panel (App\Services\Payment\PanelPembayaran). Dipakai di halaman detail dan halaman edit.
--}}
@php($rp = fn ($nilai) => \App\Support\Rupiah::format($nilai))
<div class="row g-2 mb-3" data-ringkasan-pembayaran>
    <div class="col-12 col-md-4">
        <div class="border rounded p-2 h-100">
            <div class="text-muted small">Total tagihan</div>
            <div class="fw-bold" data-total-tagihan>{{ $rp($panel->totalTagihan) }}</div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="border rounded p-2 h-100">
            <div class="text-muted small">Total dibayar</div>
            <div class="fw-bold" data-total-dibayar>{{ $rp($panel->totalDibayar) }}</div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="border rounded p-2 h-100">
            @php($sisaBatal = $panel->batal() && $panel->sisa() > 0)
            <div class="text-muted small">{{ $sisaBatal ? 'Sisa (batal, tidak ditagih)' : 'Sisa tagihan' }}</div>
            <div class="fw-bold {{ $sisaBatal ? 'text-muted' : ($panel->sisa() > 0 ? 'text-danger' : 'text-success') }}" data-sisa-tagihan>{{ $rp($panel->sisa()) }}</div>
        </div>
    </div>
</div>
@if ($panel->belumDimigrasi)
    <div class="alert alert-info py-2 small" data-belum-dimigrasi>
        Riwayat pembayaran pesanan lama ini belum dimigrasi (menunggu perintah <code>pembayaran:backfill</code>).
        Angka di atas dihitung dari data lama dan tidak ditulis ke database.
    </div>
@endif
