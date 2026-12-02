
@section('content')
<div class="container mx-auto px-4 py-6">
    <!-- Modal Sukses -->
    @if(session('success'))
        <div class="fixed inset-0 flex items-center justify-center z-50 bg-gray-800 bg-opacity-50">
            <div class="bg-white p-6 rounded-lg shadow-lg max-w-sm w-full">
                <h2 class="text-xl font-semibold text-green-600">Pendaftaran Berhasil!</h2>
                <p class="mt-2 text-gray-700">{{ session('success') }}</p>
            </div>
        </div>
    @endif
</div>
@endsection
