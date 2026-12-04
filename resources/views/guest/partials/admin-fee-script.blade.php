<script>
    // Biaya layanan per metode bayar. Rumus HARUS sama persis dengan
    // App\Services\Payment\AdminFeeCalculator::calculate() (dijaga oleh test paritas JS/PHP).
    //   flat          -> nominal tetap
    //   percent_gross -> ceil(harga * r / (1 - r)), r = MDR * (1 + PPN) dari config/payment.php
    function adminFeeFor(harga, type, flatFee, rate) {
        if (type === 'flat') {
            return Math.trunc(flatFee);
        }
        if (type === 'percent_gross') {
            return Math.ceil(harga * rate / (1 - rate));
        }
        throw new Error('Tipe fee tidak dikenal: ' + type);
    }
</script>
