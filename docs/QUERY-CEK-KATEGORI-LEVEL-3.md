# Cek Kategori Level 3 di Produksi (sebelum deploy #48)

**Kenapa perlu dicek:** #48 membatasi kategori hanya 2 level (Induk > Sub). Kalau di produksi sudah ada kategori level 3 (Induk > Sub > Sub-sub), ada dua akibat:
- **Edit kategori itu akan ditolak.** Induknya adalah sub-kategori, sedangkan form hanya menerima induk level atas.
- **Program di kategori itu bisa tidak muncul di katalog.**

**Cara menjalankan:**
- **Tempat:** cPanel → phpMyAdmin → pilih database web → tab **SQL**.
- **Langkah 1–3 hanya membaca data**, jadi aman dijalankan kapan saja.
- **Langkah 4 mengubah data.** Jalankan hanya setelah hasil langkah 1 diperiksa **dan** database sudah di-backup.

---

## Langkah 1: Ringkasan (cukup lihat angkanya)

```sql
SELECT
  (SELECT COUNT(*) FROM categories c
     JOIN categories p ON p.id = c.parent_id
    WHERE p.parent_id IS NOT NULL
      AND c.id <> c.parent_id)                          AS kategori_level_3_atau_lebih,
  (SELECT COUNT(*) FROM categories
    WHERE parent_id = id)                               AS kategori_induk_diri_sendiri,
  (SELECT COUNT(*) FROM categories c
    WHERE c.parent_id IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM categories p WHERE p.id = c.parent_id)) AS kategori_induk_hilang;
```

**Hasil yang diharapkan:** ketiga kolom bernilai **0**. Kalau semuanya 0, #48 aman dideploy dan langkah 2–4 tidak perlu dijalankan.

---

## Langkah 2: Daftar kategori level 3 (jika kolom pertama > 0)

```sql
SELECT
  c.id,
  c.name                                                   AS kategori,
  c.slug,
  CONCAT(g.name, ' > ', p.name, ' > ', c.name)             AS jalur,
  p.id                                                     AS id_induk_sekarang,
  g.id                                                     AS id_kakek,
  g.parent_id                                              AS kakek_punya_induk,
  (SELECT COUNT(*) FROM programs pr
    WHERE pr.category_id = c.id AND pr.deleted_at IS NULL) AS program_aktif,
  (SELECT COUNT(*) FROM categories x
    WHERE x.parent_id = c.id)                              AS jumlah_sub
FROM categories c
JOIN categories p ON p.id = c.parent_id
JOIN categories g ON g.id = p.parent_id
WHERE c.id <> c.parent_id
ORDER BY g.name, p.name, c.name;
```

**Cara membaca:**

| Kolom | Arti |
|---|---|
| `jalur` | Posisi kategori saat ini, contoh: `Pelatihan > BNSP > Tata Boga` |
| `program_aktif` | Jumlah program yang terdampak. **Prioritaskan baris dengan angka > 0.** |
| `jumlah_sub` | Kalau > 0, kategori ini bahkan punya level 4 |
| `kakek_punya_induk` | Kalau tidak NULL, strukturnya lebih dalam dari 3 level |

Simpan hasilnya (tombol **Export** → CSV) sebagai arsip sebelum ada perubahan.

---

## Langkah 3: Cek kategori rusak (jika kolom 2 atau 3 di langkah 1 > 0)

```sql
-- Kategori yang induknya diri sendiri
SELECT id, name, slug FROM categories WHERE parent_id = id;

-- Kategori yang induknya sudah tidak ada
SELECT c.id, c.name, c.slug, c.parent_id
FROM categories c
LEFT JOIN categories p ON p.id = c.parent_id
WHERE c.parent_id IS NOT NULL AND p.id IS NULL;
```

---

## Langkah 4: Perbaikan (opsional, BACKUP DULU)

**Backup dulu:**
- **Cara paling mudah:** phpMyAdmin → pilih tabel `categories` → **Export** → SQL.
- **Atau** jalankan query ini untuk membuat salinan tabel:

```sql
CREATE TABLE categories_backup_20261208 AS SELECT * FROM categories;
```

### Pilihan A (disarankan): naikkan level 3 menjadi sub-kategori langsung di bawah induk teratasnya

Contoh: `Pelatihan > BNSP > Tata Boga` menjadi `Pelatihan > Tata Boga`. Program di dalamnya ikut pindah bersama kategorinya.

```sql
UPDATE categories c
JOIN categories p ON p.id = c.parent_id
JOIN categories g ON g.id = p.parent_id
SET c.parent_id = g.id
WHERE g.parent_id IS NULL
  AND c.id <> c.parent_id;
```

- Query ini hanya memperbaiki level 3 yang kakeknya sudah level atas.
- Bila langkah 2 menunjukkan level 4 atau lebih (`jumlah_sub` > 0 atau `kakek_punya_induk` tidak NULL), jalankan query yang sama sekali lagi, lalu ulangi langkah 1 sampai hasilnya 0.

### Pilihan B: rapikan manual

Bila nama sub-kategori jadi rancu setelah dinaikkan, misalnya ada dua "Tata Boga" di bawah induk yang sama, rapikan manual lewat admin **setelah** #48 dideploy:
- pindahkan programnya ke sub-kategori yang benar;
- hapus kategori level 3 yang sudah kosong.

### Perbaikan kategori rusak dari langkah 3

```sql
-- Induk diri sendiri / induk hilang -> jadikan kategori level atas
UPDATE categories SET parent_id = NULL WHERE parent_id = id;

UPDATE categories c
LEFT JOIN categories p ON p.id = c.parent_id
SET c.parent_id = NULL
WHERE c.parent_id IS NOT NULL AND p.id IS NULL;
```

---

## Langkah 5: Verifikasi

1. Jalankan ulang **langkah 1**. Ketiga kolom harus **0**.
2. Buka halaman katalog program di web dan pastikan program dari kategori yang tadi terdampak muncul.
3. Bila semua beres, tabel backup boleh dihapus setelah 1–2 minggu:

```sql
DROP TABLE categories_backup_20261208;
```
