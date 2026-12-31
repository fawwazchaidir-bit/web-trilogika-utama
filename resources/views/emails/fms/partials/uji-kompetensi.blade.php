{{--
    Kalimat tambahan email DP untuk program berujian (B1). Dipanggil hanya bila $isi->adaKalimatUjiKompetensi() benar: invoice
    DP yang masih punya sisa tagihan DAN program berujian. Teks dari FmsEmailIsi::KALIMAT_UJI_KOMPETENSI (satu sumber dengan
    versi teks). SAAT INI tidak pernah tampil: belum ada penanda program berujian yang andal (FmsEmailIsi::programBerujian()).
    Bergaya aksen kuning seperti blok sisa pembayaran: ini syarat yang harus terbaca, bukan ajakan.
--}}
<div style="height:22px;line-height:22px;font-size:22px;mso-line-height-rule:exactly;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#fff6e3;border:1px solid #f1d9a6;border-left:5px solid #d9902f;border-radius:10px;">
<tr>
<td style="padding:14px 18px;font-size:15px;line-height:24px;color:#4a3a1c;">{{ \App\Services\Fms\FmsEmailIsi::KALIMAT_UJI_KOMPETENSI }}</td>
</tr>
</table>
