{{--
    Field SEO untuk form admin (artikel, portofolio, kategori, program).
    Variabel:
      $model     : model yang diedit (null untuk form tambah)
      $altField  : true = tampilkan "Teks Alt Gambar" (artikel/portofolio/program); false untuk kategori
      $seoPrefix : awalan id elemen supaya tidak bentrok bila partial dipakai dua kali (default "seo")
    Kosongkan semua field: judul dan deskripsi dibuat otomatis dari judul + ringkasan isi.
--}}
@php
    $seoPrefix = $seoPrefix ?? 'seo';
    $altField = $altField ?? true;
@endphp
<div class="col-12">
    <div class="form-group border rounded p-3 mt-2" data-seo-fields="{{ $seoPrefix }}">
        <h6 class="mb-1">SEO &amp; Gambar</h6>
        <small class="text-muted d-block mb-3">
            Tampil di hasil pencarian Google dan saat tautan dibagikan ke WhatsApp/sosial media.
            Boleh dikosongkan: sistem membuatnya otomatis dari judul dan ringkasan isi.
        </small>

        <label class="form-label" for="{{ $seoPrefix }}_meta_title">Meta Title</label>
        <input type="text" name="meta_title" id="{{ $seoPrefix }}_meta_title" class="form-control" maxlength="60"
            value="{{ old('meta_title', $model->meta_title ?? '') }}" placeholder="Judul di hasil pencarian (maks. 60 karakter)">
        <small class="text-muted"><span data-count-for="{{ $seoPrefix }}_meta_title">0</span>/60 karakter</small>
        @error('meta_title')<small class="text-danger d-block">{{ $message }}</small>@enderror

        <label class="form-label mt-3" for="{{ $seoPrefix }}_meta_description">Meta Description</label>
        <textarea name="meta_description" id="{{ $seoPrefix }}_meta_description" class="form-control" rows="3" maxlength="160"
            placeholder="Ringkasan di hasil pencarian (maks. 160 karakter)">{{ old('meta_description', $model->meta_description ?? '') }}</textarea>
        <small class="text-muted"><span data-count-for="{{ $seoPrefix }}_meta_description">0</span>/160 karakter</small>
        @error('meta_description')<small class="text-danger d-block">{{ $message }}</small>@enderror

        @if ($altField)
            <label class="form-label mt-3" for="{{ $seoPrefix }}_image_alt">Teks Alt Gambar</label>
            <input type="text" name="image_alt" id="{{ $seoPrefix }}_image_alt" class="form-control" maxlength="255"
                value="{{ old('image_alt', $model->image_alt ?? '') }}" placeholder="Jelaskan isi gambar singkat, mis. &quot;Peserta pelatihan Training of Trainers&quot;">
            <small class="text-muted">Untuk pembaca layar dan Google Images. Kosong = memakai judul.</small>
            @error('image_alt')<small class="text-danger d-block">{{ $message }}</small>@enderror
        @endif
    </div>
</div>

<script>
    (function () {
        document.querySelectorAll('[data-seo-fields="{{ $seoPrefix }}"] [data-count-for]').forEach(function (hitung) {
            var input = document.getElementById(hitung.getAttribute('data-count-for'));
            if (!input) return;
            var perbarui = function () { hitung.textContent = input.value.length; };
            input.addEventListener('input', perbarui);
            perbarui();
        });
    })();
</script>
