{{--
    Bagian form program (tambah dan ubah): meta SEO + builder kurikulum.
    Variabel: $program (null untuk form tambah).
    Kurikulum dikirim sebagai JSON di input tersembunyi "curriculum": [{title, materi: [{name, jp}]}].
--}}
@php
    $kurikulumAwal = [];
    $kurikulumOld = old('curriculum');
    if (is_string($kurikulumOld)) {
        $decoded = json_decode($kurikulumOld, true);
        $kurikulumAwal = is_array($decoded) ? $decoded : [];
    } elseif (isset($program)) {
        $kurikulumAwal = $program->kurikulum_sections;
    }
@endphp

<div class="col-12">
    <div class="form-section">
        <h6 class="mb-1">SEO Halaman Program</h6>
        <small class="text-muted d-block mb-2">Tampil di hasil pencarian Google. Kosongkan untuk memakai judul bawaan situs.</small>

        <label class="form-label" for="meta_title">Meta Title</label>
        <input type="text" name="meta_title" id="meta_title" class="form-control" maxlength="60"
            value="{{ old('meta_title', $program->meta_title ?? '') }}" placeholder="Judul di hasil pencarian (maks. 60 karakter)">
        <small class="text-muted"><span data-count-for="meta_title">0</span>/60 karakter</small>

        <label class="form-label mt-3" for="meta_description">Meta Description</label>
        <textarea name="meta_description" id="meta_description" class="form-control" rows="3" maxlength="160"
            placeholder="Ringkasan di hasil pencarian (maks. 160 karakter)">{{ old('meta_description', $program->meta_description ?? '') }}</textarea>
        <small class="text-muted"><span data-count-for="meta_description">0</span>/160 karakter</small>

        <label class="form-label mt-3" for="meta_keywords">Meta Keywords</label>
        <input type="text" name="meta_keywords" id="meta_keywords" class="form-control" maxlength="255"
            value="{{ old('meta_keywords', $program->meta_keywords ?? '') }}" placeholder="Pisahkan dengan koma, mis. k3, bnsp, pelatihan">
        @error('meta_title')<small class="text-danger d-block">{{ $message }}</small>@enderror
        @error('meta_description')<small class="text-danger d-block">{{ $message }}</small>@enderror
        @error('meta_keywords')<small class="text-danger d-block">{{ $message }}</small>@enderror
    </div>
</div>

<div class="col-12">
    <div class="form-section">
        <h6 class="mb-1">Kurikulum</h6>
        <small class="text-muted d-block mb-2">Daftar bagian dan materi (dengan jumlah JP). Tampil di halaman detail bila program tidak memakai skema unit kompetensi.</small>

        <input type="hidden" name="curriculum" id="curriculum-json" value="[]">
        <div id="kurikulum-builder" data-awal='@json($kurikulumAwal, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)'></div>
        <button type="button" class="btn btn-outline-primary btn-sm mt-2" id="kurikulum-tambah-bagian">
            <i class="bi bi-plus-lg"></i> Tambah Bagian
        </button>
        @error('curriculum')<small class="text-danger d-block mt-1">{{ $message }}</small>@enderror
    </div>
</div>

<script>
    (function () {
        var builder = document.getElementById('kurikulum-builder');
        var hidden = document.getElementById('curriculum-json');
        if (!builder || !hidden) return;

        var awal = [];
        try { awal = JSON.parse(builder.getAttribute('data-awal')) || []; } catch (e) { awal = []; }

        function el(tag, attrs, children) {
            var node = document.createElement(tag);
            Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
            (children || []).forEach(function (c) { node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
            return node;
        }

        function sync() {
            var data = [];
            builder.querySelectorAll('[data-bagian]').forEach(function (bagian) {
                var title = bagian.querySelector('[data-title]').value.trim();
                var materi = [];
                bagian.querySelectorAll('[data-materi]').forEach(function (baris) {
                    var name = baris.querySelector('[data-name]').value.trim();
                    var jp = baris.querySelector('[data-jp]').value.replace(/\D/g, '').slice(0, 10);
                    if (name !== '') materi.push({ name: name, jp: jp });
                });
                if (title !== '' || materi.length) data.push({ title: title, materi: materi });
            });
            hidden.value = JSON.stringify(data);
        }

        function barisMateri(materi) {
            var baris = el('div', { 'class': 'input-group input-group-sm mb-1', 'data-materi': '' });
            var name = el('input', { type: 'text', 'class': 'form-control', placeholder: 'Nama materi', maxlength: '255', 'data-name': '' });
            var jp = el('input', { type: 'text', 'class': 'form-control', placeholder: 'JP', maxlength: '10', inputmode: 'numeric', style: 'max-width: 80px', 'data-jp': '' });
            var hapus = el('button', { type: 'button', 'class': 'btn btn-outline-danger', title: 'Hapus materi' }, ['×']);
            name.value = (materi && materi.name) || '';
            jp.value = (materi && materi.jp !== undefined && materi.jp !== null) ? String(materi.jp) : '';
            hapus.addEventListener('click', function () { baris.remove(); sync(); });
            [name, jp].forEach(function (i) { i.addEventListener('input', sync); });
            [name, jp, hapus].forEach(function (n) { baris.appendChild(n); });
            return baris;
        }

        function tambahBagian(data) {
            var bagian = el('div', { 'class': 'border rounded p-2 mb-2', 'data-bagian': '' });
            var title = el('input', { type: 'text', 'class': 'form-control form-control-sm fw-bold', placeholder: 'Judul bagian / modul', maxlength: '255', 'data-title': '' });
            var daftar = el('div', { 'class': 'mt-2' });
            var tambahMateri = el('button', { type: 'button', 'class': 'btn btn-outline-secondary btn-sm' }, ['+ Materi']);
            var hapus = el('button', { type: 'button', 'class': 'btn btn-outline-danger btn-sm ms-1' }, ['Hapus Bagian']);
            title.value = (data && data.title) || '';
            ((data && Array.isArray(data.materi)) ? data.materi : []).forEach(function (m) { daftar.appendChild(barisMateri(m)); });
            title.addEventListener('input', sync);
            tambahMateri.addEventListener('click', function () { daftar.appendChild(barisMateri(null)); sync(); });
            hapus.addEventListener('click', function () { bagian.remove(); sync(); });
            [title, daftar, tambahMateri, hapus].forEach(function (n) { bagian.appendChild(n); });
            builder.appendChild(bagian);
        }

        (Array.isArray(awal) ? awal : []).forEach(tambahBagian);
        document.getElementById('kurikulum-tambah-bagian').addEventListener('click', function () { tambahBagian(null); sync(); });
        sync();

        var form = builder.closest('form');
        if (form) form.addEventListener('submit', sync);

        // Penghitung karakter meta SEO
        ['meta_title', 'meta_description'].forEach(function (id) {
            var input = document.getElementById(id);
            var hitung = document.querySelector('[data-count-for="' + id + '"]');
            if (!input || !hitung) return;
            function perbarui() { hitung.textContent = input.value.length; }
            input.addEventListener('input', perbarui);
            perbarui();
        });
    })();
</script>
