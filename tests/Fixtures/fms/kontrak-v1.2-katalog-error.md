<!--
Kutipan UTUH (tanpa diubah) dari kontrak integrasi FMS v1.2, bagian 7 "Katalog error": tabel error dan paragraf
"Daftar kode reason yang masuk kotak masuk" (18 alasan). Dipakai tes FmsAlasanTest dan FmsKlasifikasiTest untuk membandingkan
daftar alasan, status HTTP, dan kolom "Pengecualian" di kontrak dengan kode web secara programatik.

Sumber : repositori FMS (triogikaedutama), berkas docs/INTEGRASI-WEB-UTAMA.md pada commit
         edc593f9086f53b15ff2cbfb6b6aec64db682004 (kontrak v1.2, revisi 2026-12-21)
Cara   : git show edc593f9086f53b15ff2cbfb6b6aec64db682004:docs/INTEGRASI-WEB-UTAMA.md  -> baris 467-498 (tabel) dan 500 (daftar reason)

Bila kontrak naik versi, ganti isi berkas ini dengan kutipan versi baru; tes akan menunjukkan alasan yang belum diikuti kode.
-->

| HTTP | `code` | `reason` | Arti | Pengecualian | Sifat → tindakan web |
|------|--------|----------|------|:-:|----------------------|
| 400 | `BAD_REQUEST` / `IDEMPOTENCY_*` | — | Header/format/badan JSON salah, `Content-Type` bukan JSON, kunci idempotensi hilang/tidak sah | tidak | **Permanen** → bug klien; alarm, jangan retry |
| 401/403 | `AUTH_FAILED` / `TIMESTAMP_SKEW` / `NONCE_REPLAYED` / `FORBIDDEN` / `FORBIDDEN_IP` | — | HMAC salah, jam melenceng, nonce dipakai ulang, IP/scope tidak diizinkan, kredensial dicabut | tidak | **Permanen sampai diperbaiki**; alarm; retry berkala |
| 404 | `NOT_FOUND` | `INVOICE_NOT_FOUND` | (GET) belum ada invoice untuk `orderId` | — | Normal |
| 409 | `CONFLICT` | `IDEMPOTENCY_IN_PROGRESS` | Kunci sedang diproses | tidak | **Sementara** → retry kunci SAMA (hormati `Retry-After`) |
| 409 | `CONFLICT` | `CONCURRENT_DUPLICATE` | Dua permintaan untuk pesanan/pembayaran yang sama bertabrakan dan yang ini kalah | tidak | **Sementara**, tetapi jawabannya tersimpan untuk kunci itu → kirim ulang dengan kunci **baru** (`…:r<n>`) setelah beberapa detik; kiriman itu mendapat `200` bila yang menang sudah mencatat |
| 409 | `CONFLICT` | `ACCOUNT_NOT_CONFIGURED` | Akun penerima atau go-live belum diatur / akun tidak aktif | ya | Permanen sampai Admin menyetel → Pengecualian (Proses ulang) |
| 409 | `CONFLICT` | `NUMBERING_NOT_CONFIRMED` | Penomoran invoice belum dikonfirmasi | ya | Permanen sampai Admin mengonfirmasi → Pengecualian |
| 409 | `CONFLICT` | `BOOKS_CLOSED` | Tanggal pembayaran di periode buku yang sudah ditutup | ya | Permanen sampai periode dibuka → Pengecualian |
| 409 | `CONFLICT` | `ACCOUNT_OPENING_DATE` | Tanggal pembayaran sama dengan/sebelum saldo awal akun penerima (menggantikan `BEFORE_ACCOUNT_OPENING` di v0.1) | ya | Permanen → Pengecualian (periksa saldo awal akun) |
| 409 | `CONFLICT` | `INVOICE_NUMBER_COLLISION` | Nomor invoice berikutnya sudah dipakai invoice lain (penghitung mulai lagi/dimundurkan; format penomoran tanpa token tahun/bulan pada reset tahunan/bulanan), sehingga invoice pesanan ini tidak dapat terbit | ya | Permanen sampai Administrator menaikkan nomor berikutnya atau mengubah format → Pengecualian (Proses ulang) |
| 409 | `CONFLICT` | `INVOICE_CANCELLED` | Invoice pesanan ini sudah dibatalkan Finance, lalu datang pembayaran baru | ya | Permanen → Pengecualian (ditangani manual) |
| 409 | `CONFLICT` | `SETTLED_BY_CREDIT_NOTE` | **[v1.1]** Invoice pesanan ini sudah punya nota kredit terbit sehingga sisa yang masih dapat dibayar (sisa tagihan − nota kredit) sudah habis; pembayaran baru tidak dapat dicatat. Juga jawaban untuk penolakan trigger "pembayaran melebihi sisa tagihan setelah nota kredit" yang kalah balapan | ya | Permanen → Pengecualian (dapat diperbaiki di FMS): bila nota kredit keliru, Finance Manager membatalkannya lalu **Proses ulang**; bila benar, kembalikan uang peserta (refund) lalu **Tandai selesai** beserta alasan |
| 409 | `CONFLICT` | `INVOICE_NOT_ISSUED` | Invoice pesanan ini ada tetapi belum berstatus terbit (hampir mustahil: invoice web dibuat dan diterbitkan dalam satu transaksi) | tidak | Permanen → laporkan ke tim FMS |
| 409 | `CONFLICT` | `CLIENT_INACTIVE` | Kredensial dicabut di tengah pemrosesan (jarang; biasanya sudah `401` lebih dulu) | tidak | Permanen |
| 422 | `VALIDATION` | (per field, tanpa `reason`) | Skema/nominal salah | tidak | Permanen → bug klien |
| 422 | `VALIDATION` | `PRICE_MISMATCH` | `totalBill ≠ programPrice − discountAmount` / hasil hitung FMS ≠ `totalBill` | ya | Permanen → Pengecualian (perbaiki data di web, kirim ulang) |
| 422 | `VALIDATION` | `REGISTRATION_MISMATCH` | Data pendaftaran berbeda dari event pertama pesanan itu | ya | Permanen → Pengecualian |
| 422 | `VALIDATION` | `OVERPAYMENT` | Nominal melebihi sisa tagihan (termasuk invoice yang sudah lunas). **[v1.1]** Dibandingkan dengan sisa **setelah nota kredit** (`payable`) | ya | Permanen → Pengecualian |
| 422 | `VALIDATION` | `EXTERNAL_ID_REUSED` | `externalId` sama, isi beda | ya | Permanen → Pengecualian (+alarm: kemungkinan bug web) |
| 422 | `VALIDATION` | `KIND_MISMATCH` | Jenis tidak cocok dengan nominal/sisa (`penuh` bukan sebesar total atau bukan pembayaran pertama; `dp` sebesar atau melebihi sisa) | ya | Permanen → Pengecualian |
| 422 | `VALIDATION` | `KIND_NOT_SUPPORTED` | `kind = pelunasan` (fase 2) | ya | Permanen → Pengecualian (catat manual di FMS) |
| 422 | `VALIDATION` | `PROGRAM_PERIOD_REQUIRED` | **[v1.1]** Invoice bertanggal ≥ `accrualStartDate` wajib berperiode pelaksanaan program, tetapi kiriman tidak membawa jadwal yang dapat dipakai (kosong, satu sisi, atau lebih dari 366 hari) dan produk `WEB-<id>` belum "diakui saat terbit". `fieldErrors`: `registration.program.scheduleStart` | ya | Permanen sampai jadwal diperbaiki atau produk ditandai → Pengecualian (dapat diperbaiki di FMS). Web: kirim ulang dengan jadwal lengkap (kunci baru `…:r<n>`). Atau Administrator/Finance Manager menandai produk "diakui saat terbit" lalu **Proses ulang** (§6 WI-1) |
| 422 | `VALIDATION` | `PROGRAM_PERIOD_INVALID` | **[v1.1]** `scheduleEnd` sebelum `scheduleStart` pada invoice bertanggal ≥ `accrualStartDate` (produk bukan "diakui saat terbit"). `fieldErrors`: `registration.program.scheduleEnd` | ya | Permanen → Pengecualian (bukan perbaikan di FMS: data jadwal di web keliru). Perbaiki di web lalu kirim ulang dengan kunci baru |
| 422 | `VALIDATION` | `FRAUD_NOT_ACCEPTED` | **[v1.2, #113]** `transactionStatus = capture` tetapi `fraudStatus` bukan `accept` (`challenge`, `deny`, atau tidak dikirim). `fieldErrors`: `payment.midtrans.fraudStatus` | ya | Permanen sampai Midtrans memutuskan → Pengecualian (**bukan** perbaikan di FMS: **Proses ulang** atas isi yang sama ditolak lagi). Web: jangan kirim `capture` yang belum `accept`; setelah Midtrans menyetujui, kirim ulang dengan status terbaru, `externalId` sama, kunci baru (`…:r<n>`) → baris menutup sendiri. Bila ditolak/batal: Finance **Tandai selesai** beserta alasan |
| 422 | `VALIDATION` | `TAX_PROFILE_MISMATCH` | **[v1.2, #110]** Pengaturan perusahaan berstatus PKP (`company_settings.isPkp = true`), padahal invoice web diterbitkan tanpa PPN. Hanya untuk **event pertama** pesanan (invoice belum ada); tanpa `fieldErrors` | ya | Permanen sampai profil pajak dikoreksi → Pengecualian (dapat diperbaiki di FMS): Administrator memeriksa **Pajak → Ubah profil pajak**; bila lembaga memang bukan PKP, hapus centang PKP lalu **Proses ulang**. Bila lembaga sudah PKP: jangan ubah profil — integrasi belum mendukung PPN; tangani manual lalu **Tandai selesai** dan minta keputusan baru. Web: event `GAGAL`, berhenti retry otomatis, **Kirim ulang** (kunci baru) setelah dikoreksi |
| 422 | `VALIDATION` | `PAID_AT_IN_FUTURE` | `paidAt` > 5 menit di depan jam FMS | ya | Sampai waktunya lewat → Pengecualian (periksa jam server web) |
| 422 | `VALIDATION` | `BEFORE_GO_LIVE` | `paidAt` sebelum go-live | tidak | Permanen → abaikan (web seharusnya sudah menyaring) |
| 422 | `IDEMPOTENCY_KEY_REUSED` | — | Kunci sama, badan beda | tidak | Permanen → bug klien |
| 429 | `RATE_LIMITED` | — | Terlalu cepat | tidak | **Sementara** → backoff (`Retry-After`) |
| 5xx / jaringan / timeout | — | — | Gangguan | tidak | **Sementara** → retry backoff, kunci SAMA |

Daftar kode `reason` yang masuk kotak masuk (**18** pada v1.2; 16 pada v1.1; 13 pada v1.0): `ACCOUNT_NOT_CONFIGURED`, `NUMBERING_NOT_CONFIRMED`, `BOOKS_CLOSED`, `ACCOUNT_OPENING_DATE`, `PRICE_MISMATCH`, `REGISTRATION_MISMATCH`, `OVERPAYMENT`, `EXTERNAL_ID_REUSED`, `KIND_MISMATCH`, `KIND_NOT_SUPPORTED`, `PAID_AT_IN_FUTURE`, `INVOICE_CANCELLED`, `INVOICE_NUMBER_COLLISION`, **[v1.1]** `PROGRAM_PERIOD_REQUIRED`, `PROGRAM_PERIOD_INVALID`, `SETTLED_BY_CREDIT_NOTE`, **[v1.2]** `FRAUD_NOT_ACCEPTED`, `TAX_PROFILE_MISMATCH` — hanya untuk `409`/`422` yang punya `reason` dari daftar itu. `BEFORE_GO_LIVE`, `CONCURRENT_DUPLICATE`, kegagalan bentuk skema, dan semua kegagalan autentikasi/idempotensi cukup tercatat di audit log mesin.
