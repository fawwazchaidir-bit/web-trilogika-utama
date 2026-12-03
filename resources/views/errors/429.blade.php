<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Terlalu Banyak Permintaan</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
</head>

<body>
    <div class="container">
        <div class="px-4 py-5 my-5 text-center">
            <img class="d-block mx-auto mb-4" src="{{ asset('image/lpkk.png') }}" alt="" width="200">
            <h1 class="display-5 fw-bold text-body-emphasis">429</h1>
            <h3>Terlalu Banyak Permintaan</h3>
            <div class="col-lg-6 mx-auto">
                <p class="lead mb-4">{{ $exception->getMessage() ?: 'Mohon tunggu sebentar lalu coba lagi.' }}</p>
                <a href="{{ url('/') }}" class="btn btn-primary">Kembali ke Beranda</a>
            </div>
        </div>
    </div>
</body>

</html>
