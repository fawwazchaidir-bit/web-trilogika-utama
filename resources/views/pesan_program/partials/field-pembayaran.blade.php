{{--
    Isian pembayaran manual yang sama untuk tombol status (halaman edit) dan "Catat Pembayaran" (panel detail).
    Variabel: $idAwalan (awalan id unik per form), $nominalBawaan (int|null).
    Nilai lama (old) dipulihkan bila validasi gagal. Semua keluaran di-escape.
--}}
@php
    $hariIni = now()->toDateString();
@endphp
<div class="row g-3">
    <div class="col-12 col-md-6">
        <label for="{{ $idAwalan }}-nominal" class="form-label">Nominal (Rp) <span class="text-danger">*</span></label>
        <input type="text" inputmode="numeric" autocomplete="off" name="nominal" id="{{ $idAwalan }}-nominal"
            class="form-control @error('nominal') is-invalid @enderror" placeholder="mis. 1500000"
            value="{{ old('nominal', $nominalBawaan) }}" data-nominal-bawaan="{{ $nominalBawaan }}">
        @error('nominal')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Tanpa biaya admin. Boleh diubah (mis. diskon kesepakatan); titik ribuan boleh dipakai.</div>
    </div>
    <div class="col-12 col-md-6">
        <label for="{{ $idAwalan }}-dibayar-at" class="form-label">Tanggal bayar <span class="text-danger">*</span></label>
        <input type="date" name="dibayar_at" id="{{ $idAwalan }}-dibayar-at" max="{{ $hariIni }}"
            class="form-control @error('dibayar_at') is-invalid @enderror" value="{{ old('dibayar_at', $hariIni) }}">
        @error('dibayar_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-6">
        <label for="{{ $idAwalan }}-metode" class="form-label">Metode <span class="text-danger">*</span></label>
        <select name="metode" id="{{ $idAwalan }}-metode" class="form-select @error('metode') is-invalid @enderror">
            <option value="">Pilih metode</option>
            @foreach (\App\Models\PembayaranPesanan::LABEL_METODE_MANUAL as $nilai => $label)
                <option value="{{ $nilai }}" @selected(old('metode') === $nilai)>{{ $label }}</option>
            @endforeach
        </select>
        @error('metode')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-6">
        <label for="{{ $idAwalan }}-no-kwitansi" class="form-label">No. kwitansi</label>
        <input type="text" name="no_kwitansi" id="{{ $idAwalan }}-no-kwitansi" maxlength="100"
            class="form-control @error('no_kwitansi') is-invalid @enderror" value="{{ old('no_kwitansi') }}">
        @error('no_kwitansi')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12">
        <label for="{{ $idAwalan }}-bukti" class="form-label">Bukti pembayaran</label>
        <input type="file" name="bukti_bayar" id="{{ $idAwalan }}-bukti" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
            class="form-control @error('bukti_bayar') is-invalid @enderror">
        @error('bukti_bayar')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Opsional. JPG, PNG, atau PDF, maksimal {{ \App\Services\Payment\PembayaranService::MAKS_BUKTI_KB / 1024 }} MB. Disimpan privat (hanya admin yang bisa mengunduh).</div>
    </div>
    <div class="col-12">
        <label for="{{ $idAwalan }}-catatan" class="form-label">Catatan</label>
        <textarea name="catatan" id="{{ $idAwalan }}-catatan" rows="2" maxlength="2000"
            class="form-control @error('catatan') is-invalid @enderror">{{ old('catatan') }}</textarea>
        @error('catatan')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
</div>
