<?php
    use App\Helpers\MetaPixelHelper;
    use App\Models\Program;

    // Pixel yang dipakai (satu pixel per halaman), selalu lewat MetaPixelHelper supaya
    // saklar META_PIXEL_ENABLED, guard APP_ENV, dan validasi format berlaku di semua jalur:
    // 1. $pixelId eksplisit (mis. pixel iklan di layout /meta, sudah diselesaikan helper)
    // 2. pixel program (bila $program adalah Program dan punya meta_pixel_id valid)
    // 3. pixel global (META_PIXEL_ID)
    // 4. tidak ada pelacakan
    $finalPixelId = null;

    if (isset($pixelId) && ! empty($pixelId)) {
        $finalPixelId = MetaPixelHelper::isActive() ? $pixelId : null;
    } else {
        $finalPixelId = MetaPixelHelper::getPixelIdForProgram(($program ?? null) instanceof Program ? $program : null);
    }

    // Apa pun sumbernya, hanya Pixel ID berformat angka (5-20 digit) yang boleh dicetak ke JavaScript.
    if (! MetaPixelHelper::isValidPixelId($finalPixelId)) {
        $finalPixelId = null;
    }

    // Nama event hanya huruf (ViewContent, Search, Contact, PageView, ...); selain itu diabaikan.
    $namaEvent = (isset($metaPixelEvent) && is_string($metaPixelEvent) && preg_match('/^[A-Za-z]+$/', $metaPixelEvent) === 1)
        ? $metaPixelEvent
        : null;
?>

<?php if($finalPixelId): ?>
<!-- Meta Pixel Code -->
<script>
!function(f,b,e,v,n,t,s)
{if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};
if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];
s.parentNode.insertBefore(t,s)}(window, document,'script',
'https://connect.facebook.net/en_US/fbevents.js');
fbq('init', <?php echo json_encode((string) $finalPixelId, JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_APOS); ?>);
<?php if($namaEvent === 'PageView'): ?>
fbq('track', 'PageView', <?php echo json_encode($metaPixelData ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT | JSON_HEX_TAG); ?>);
<?php else: ?>
// PageView selalu dikirim satu kali per halaman (juga di halaman yang punya event lain).
window.fbq && fbq('track', 'PageView');
<?php if($namaEvent): ?>
fbq('track', '<?php echo $namaEvent; ?>', <?php echo json_encode($metaPixelData ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT | JSON_HEX_TAG); ?>);
<?php endif; ?>
<?php endif; ?>
</script>
<noscript>
<img height="1" width="1" style="display:none" alt=""
src="https://www.facebook.com/tr?id=<?php echo rawurlencode((string) $finalPixelId); ?>&ev=PageView&noscript=1" />
</noscript>
<!-- End Meta Pixel Code -->
<?php endif; ?>

<?php /* Pembantu pengiriman event konversi dari JS halaman. Selalu dicetak (juga saat pixel mati) agar
         halaman cukup memanggil window.metaTrack tanpa cek lagi; tidak pernah melempar error. */ ?>
<script>
(function (w) {
    // Kirim satu event {eventName, eventID, data}. Satu eventID hanya dikirim sekali per perangkat:
    // Meta TIDAK menghapus duplikat dua event browser yang eventID-nya sama, jadi penjaga ini
    // (localStorage + cadangan memori) adalah satu-satunya pelindung dari event ganda.
    w.metaTrack = function (ev) {
        try {
            if (!ev || !ev.eventName || !ev.eventID || typeof w.fbq !== 'function') { return false; }
            var key = 'meta_sent:' + ev.eventID;
            w.__metaSent = w.__metaSent || {};
            if (w.__metaSent[key]) { return false; }
            try { if (w.localStorage.getItem(key)) { w.__metaSent[key] = 1; return false; } } catch (e) {}
            w.fbq('track', ev.eventName, ev.data || {}, { eventID: ev.eventID });
            w.__metaSent[key] = 1;
            try { w.localStorage.setItem(key, String(new Date().getTime())); } catch (e) {}
            return true;
        } catch (e) { return false; }
    };
    w.metaTrackAll = function (list) {
        try { (list || []).forEach(function (ev) { w.metaTrack(ev); }); } catch (e) {}
    };
})(window);
</script>
