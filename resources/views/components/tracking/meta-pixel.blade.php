<?php
    use App\Helpers\MetaPixelHelper;
    
    // Get pixel ID with priority:
    // 1. Explicit pixelId passed to component
    // 2. Program-specific pixel (if $program is set and has meta_pixel_id)
    // 3. Global pixel from config
    // 4. None (no tracking)
    
    $finalPixelId = null;
    
    if (isset($pixelId) && !empty($pixelId)) {
        // Priority 1: Explicit pixel ID passed
        $finalPixelId = $pixelId;
    } elseif (isset($program)) {
        // Priority 2 & 3: Use helper to get program-specific or global
        $finalPixelId = MetaPixelHelper::getPixelIdForProgram($program);
    } elseif (config('tracking.meta_pixel.enabled')) {
        // Fallback: Global pixel only
        $finalPixelId = config('tracking.meta_pixel.pixel_id');
    }

    // Apa pun sumbernya, hanya Pixel ID berformat angka (5-20 digit) yang boleh dicetak ke JavaScript.
    if (!MetaPixelHelper::isValidPixelId($finalPixelId)) {
        $finalPixelId = null;
    }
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
<?php if(isset($metaPixelEvent) && $metaPixelEvent): ?>
fbq('track', '<?php echo htmlspecialchars($metaPixelEvent, ENT_QUOTES, 'UTF-8'); ?>', <?php echo json_encode($metaPixelData ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT | JSON_HEX_TAG); ?>);
<?php else: ?>
// Default PageView tracking
window.fbq && fbq('track', 'PageView');
<?php endif; ?>
</script>
<noscript>
<img height="1" width="1" style="display:none" alt=""
src="https://www.facebook.com/tr?id=<?php echo rawurlencode((string) $finalPixelId); ?>&ev=PageView&noscript=1" />
</noscript>
<!-- End Meta Pixel Code -->
<?php endif; ?>
