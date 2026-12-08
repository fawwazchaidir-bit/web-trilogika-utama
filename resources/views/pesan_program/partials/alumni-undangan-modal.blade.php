{{--
    Hasil "Jadikan Alumni" untuk akun BARU. Dipakai oleh halaman pendaftar program dan pendaftar webinar.

    Password alumni TIDAK PERNAH dibuat atau ditampilkan di sini. Akun dibuat dengan password acak yang tidak
    diketahui siapa pun, lalu sistem mengirim email undangan berisi link untuk mengatur password sendiri.
    Hanya bila email gagal terkirim, modal menampilkan LINK atur password (kedaluwarsa, sekali pakai, bukan
    password) supaya admin bisa menyampaikannya lewat kanal yang aman. Link dihapus dari halaman saat modal ditutup.
--}}
<div class="modal fade" id="alumniCredentialModal" tabindex="-1" aria-labelledby="alumniCredentialModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title text-white" id="alumniCredentialModalLabel">
                    <i class="bi bi-mortarboard-fill me-2"></i>Alumni Berhasil Dibuat!
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-success d-none" id="alumni-undangan-ok">
                    <i class="bi bi-envelope-check-fill me-2"></i>
                    <strong>Email undangan sudah dikirim.</strong> Alumni mengatur password sendiri lewat link di email itu
                    (berlaku <span class="alumni-link-jam">24</span> jam). Anda tidak perlu menyimpan atau mengirim password apa pun.
                </div>
                <div class="alert alert-warning d-none" id="alumni-undangan-gagal">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <strong>Email undangan gagal terkirim.</strong> Salin link atur password di bawah dan sampaikan ke alumni
                    lewat kanal yang aman. Link hanya tampil sekali, berlaku <span class="alumni-link-jam">24</span> jam, dan hanya
                    bisa dipakai untuk mengatur password (bukan password itu sendiri).
                </div>
                <div class="alert alert-danger d-none" id="alumni-undangan-gagal-tanpa-link">
                    <i class="bi bi-exclamation-octagon-fill me-2"></i>
                    <strong>Email undangan gagal terkirim dan link tidak bisa dibuat.</strong> Akun sudah tersimpan. Buka
                    <em>Daftar User</em>, cari akun ini, lalu pakai tombol <em>Salin Link Reset</em> setelah SMTP diperbaiki.
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold" for="alumni-cred-email"><i class="bi bi-envelope me-1"></i>Email</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="alumni-cred-email" readonly>
                        <button class="btn btn-outline-primary" type="button" onclick="copyAlumniField('alumni-cred-email', this)">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </div>
                </div>
                <div class="mb-3 d-none" id="alumni-link-wrap">
                    <label class="form-label fw-bold" for="alumni-cred-link"><i class="bi bi-link-45deg me-1"></i>Link atur password</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="alumni-cred-link" readonly autocomplete="off">
                        <button class="btn btn-outline-primary" type="button" onclick="copyAlumniField('alumni-cred-link', this)">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </div>
                </div>
                <div class="d-none" id="alumni-copy-semua-wrap">
                    <hr>
                    <button class="btn btn-primary w-100" type="button" onclick="copyPesanUndanganAlumni()">
                        <i class="bi bi-clipboard-check me-1"></i> Copy Pesan Siap Kirim
                    </button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<script>
    function copyAlumniField(elementId, btn) {
        const input = document.getElementById(elementId);
        navigator.clipboard.writeText(input.value).then(() => {
            btn.innerHTML = '<i class="bi bi-check-lg"></i> Copied!';
            btn.classList.remove('btn-outline-primary');
            btn.classList.add('btn-success');
            setTimeout(() => {
                btn.innerHTML = '<i class="bi bi-clipboard"></i> Copy';
                btn.classList.remove('btn-success');
                btn.classList.add('btn-outline-primary');
            }, 2000);
        });
    }

    // Pesan siap kirim (hanya saat email gagal): email + link atur password, TANPA password apa pun.
    function copyPesanUndanganAlumni() {
        const email = document.getElementById('alumni-cred-email').value;
        const link = document.getElementById('alumni-cred-link').value;
        const jam = document.querySelector('.alumni-link-jam').textContent;
        const text = 'Akun Alumni Trilogika Edutama\n\nEmail: ' + email
            + '\nLink untuk mengatur password Anda (berlaku ' + jam + ' jam, sekali pakai): ' + link
            + '\n\nSetelah mengatur password, silakan login di: {{ url('/login') }}';
        navigator.clipboard.writeText(text).then(() => {
            Toastify({ text: 'Pesan undangan berhasil dicopy!', duration: 3000, close: true, gravity: "top", position: "right", style: { background: "#28a745" } }).showToast();
        });
    }

    // Dipanggil dengan respons promoteToAlumni untuk akun baru (akun_baru = true).
    function tampilkanUndanganAlumni(r) {
        const terkirim = !!r.undangan_terkirim;
        const adaLink = !!r.link_undangan;
        const jam = Math.max(1, Math.round((r.link_berlaku_menit || 1440) / 60));

        document.getElementById('alumni-cred-email').value = r.email || '';
        document.getElementById('alumni-cred-link').value = r.link_undangan || '';
        document.querySelectorAll('.alumni-link-jam').forEach(el => { el.textContent = jam; });

        document.getElementById('alumni-undangan-ok').classList.toggle('d-none', !terkirim);
        document.getElementById('alumni-undangan-gagal').classList.toggle('d-none', terkirim || !adaLink);
        document.getElementById('alumni-undangan-gagal-tanpa-link').classList.toggle('d-none', terkirim || adaLink);
        document.getElementById('alumni-link-wrap').classList.toggle('d-none', !adaLink);
        document.getElementById('alumni-copy-semua-wrap').classList.toggle('d-none', !adaLink);

        $('#alumniCredentialModal').modal('show');
    }

    // Link hanya tampil sekali: hapus dari halaman begitu modal ditutup.
    document.getElementById('alumniCredentialModal').addEventListener('hidden.bs.modal', function () {
        document.getElementById('alumni-cred-link').value = '';
    });
</script>
