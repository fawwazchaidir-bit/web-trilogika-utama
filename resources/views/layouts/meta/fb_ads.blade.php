@extends('layouts.meta')

@section('content')
    <div
        class="min-h-screen bg-gradient-to-br from-blue-50 via-indigo-50 to-purple-50 px-4 py-12 transition-all duration-300 ease-in-out sm:px-6 lg:px-8">
        <div class="max-w-4xl mx-auto">
            <!-- Card Container -->
            <div
                class="overflow-hidden shadow-2xl bg-white/80 rounded-3xl hover:shadow-indigo-200/50 transition-all duration-300">

                <!-- Image Section -->
                <a href="{{ asset('image/fbadds/' . $data->image) }}">

                    <div class="relative w-full h-72 sm:h-96 md:h-[28rem] group overflow-hidden">
                        <!-- Background gradient overlay -->
                        <div
                            class="absolute inset-0 bg-gradient-to-b from-indigo-600/30 via-indigo-900/20 to-black/70 group-hover:opacity-75 transition-all duration-500">
                        </div>

                        <!-- Main image -->
                        <img src="{{ asset('image/fbadds/' . $data->image) }}" alt="Program Image"
                            class="object-contain w-full h-full transition-all duration-700 transform scale-100 group-hover:scale-110" />

                        <img src="{{ asset('image/fbadds/' . $data->image) }}" alt="Description of image"
                            class="w-full h-full object-contain">

                        <!-- Content overlay -->
                        <div class="absolute inset-0 flex flex-col justify-end">
                            <!-- Main content container -->
                            <div
                                class="p-6 sm:p-8 md:p-10 space-y-4 transition-all duration-500 transform translate-y-2 group-hover:translate-y-0">
                                <!-- Badge -->
                                {{-- <div
                            class="inline-flex items-center px-3 py-1 text-xs text-white bg-indigo-600/80 backdrop-blur-sm rounded-full md:text-sm group-hover:bg-indigo-500/90">

                            <span>{{$data->price}}</span>
                        </div> --}}

                                <!-- Heading and description -->
                                <div class="space-y-3">
                                    {{-- <h2
                                class="text-2xl font-bold text-white sm:text-3xl md:text-4xl group-hover:text-indigo-100 transition-all duration-300">
                                {{$data->title}}
                            </h2> --}}
                                </div>
                            </div>
                        </div>
                    </div>
                </a>
                <!-- Form Section -->
                <div class="p-6 md:p-8">
                    <div class="text-center mb-6 md:mb-8">
                        <h3 class="text-2xl font-bold text-gray-900 md:text-3xl mb-2">Berminat dengan program
                            "{{ $data->title }}" ?</h3>
                        <p class="text-sm text-gray-600 md:text-base">Silahkan
                            isi data dibawah ini, supaya kami dapat mengirimkan informasi detailnya.</p>
                    </div>

                    <!-- Form Input -->
                    <form id="registrationForm" class="space-y-6">
                        @csrf

                        <input type="hidden" name="fbads_id" value="{{ $data->id }}">
                        <!-- Menambahkan Pixel ID sebagai input tersembunyi -->
                        <input type="hidden" name="pixel_id" value="{{ $data->pixels }}">


                        <!-- Nama Lengkap -->
                        <div class="group">
                            <label for="name" class="block mb-1 text-sm font-medium text-gray-700">Nama Lengkap</label>
                            <input type="text" id="name" name="name"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl focus:ring-0 focus:border-indigo-500 transition-colors duration-200"
                                placeholder="Masukkan nama lengkap Anda" required>
                            @error('name')
                                <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                            @enderror
                        </div>

                        <!-- Nomor Telepon -->
                        <div class="group">
                            <label for="phone" class="block mb-1 text-sm font-medium text-gray-700">Nomor Telepon</label>
                            <div class="relative">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-4 pointer-events-none">
                                    <span class="text-gray-500">+62</span>
                                </div>
                                <input type="tel" id="phone" name="phone"
                                    class="w-full py-3 pl-12 pr-4 border-2 border-gray-200 rounded-xl focus:ring-0 focus:border-indigo-500 transition-colors duration-200"
                                    placeholder="8123456789" required>

                                @error('phone')
                                    <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <!-- Instansi -->
                        <div class="group">
                            <label for="institution" class="block mb-1 text-sm font-medium text-gray-700">Instansi</label>
                            <input type="text" id="institution" name="institution"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl focus:ring-0 focus:border-indigo-500 transition-colors duration-200"
                                placeholder="Nama instansi atau perusahaan" required>
                            @error('institution')
                                <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                            @enderror
                        </div>

                        <!-- Terms and Agreement -->
                        <div class="flex items-center mb-4">
                            <input type="checkbox" id="agreeCheckbox" name="agree" class="mr-2" />
                            <label for="agreeCheckbox" class="text-sm text-gray-700">Saya bersedia mendapatkan
                                informasi lengkap terkait program ini</label>
                        </div>

                        <!-- Submit Button -->
                        <button type="submit" id="submitButton"
                            class="w-full px-6 py-3 mt-6 text-white bg-indigo-600 rounded-lg disabled:opacity-50"
                            disabled>Submit</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Notification -->
    <div id="notificationModal" class="fixed inset-0 z-50 flex items-center justify-center hidden bg-black bg-opacity-50">
        <div class="bg-white p-8 rounded-lg shadow-xl text-center max-w-md w-full">
            <div class="mb-4">
                <svg class="mx-auto w-16 h-16 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
            </div>
            <h2 class="text-2xl font-bold mb-4">Pendaftaran Berhasil!</h2>
            <p class="mb-6 text-gray-600">Terima kasih telah mendaftar. Tim kami akan segera menghubungi Anda.</p>
            <button id="closeModal" class="w-full px-6 py-3 bg-indigo-600 text-white rounded-lg hover:bg-indigo-700">
                Tutup
            </button>
        </div>
    </div>

    <!-- Include intl-tel-input JS and CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/css/intlTelInput.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/js/intlTelInput.min.js"></script>


    <script>
        // Inisialisasi intl-tel-input
        const phoneInput = document.querySelector("#phone");
        const iti = window.intlTelInput(phoneInput, {
            initialCountry: "ID", // Default country (ID untuk Indonesia)
            separateDialCode: true,
            utilsScript: "https://cdnjs.cloudflare.com/ajax/libs/intl-tel-input/17.0.8/js/utils.js", // Script tambahan untuk utils
        });

        // Fungsi untuk menangani form submission
        const form = document.querySelector("form");
        form.addEventListener("submit", function(event) {
            // Ambil nomor telepon lengkap dengan kode negara
            const phoneInputValue = iti.getNumber(); // Ini sudah mencakup kode negara

            // Set nilai phone dalam form
            const phoneInputElement = form.querySelector('input[name="phone"]');
            phoneInputElement.value = phoneInputValue;

            // Lanjutkan proses submit
            handleSubmit(event);
        });

        // Fungsi untuk handle submit AJAX
        // Fungsi untuk handle submit AJAX
        function handleSubmit(event) {
            event.preventDefault(); // Menghindari pengiriman form biasa

            // Kirim form menggunakan Fetch API
            fetch("{{ route('meta.store') }}", {
                    method: 'POST',
                    body: new FormData(form),
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value
                    }
                })
                .then(response => {
                    if (response.ok) {
                        // Tampilkan modal notifikasi jika sukses
                        const notificationModal = document.querySelector('#notificationModal');
                        notificationModal.classList.remove('hidden');
                        form.reset(); // Reset form setelah pengiriman berhasil
                        checkbox.checked = false; // Matikan checkbox
                        submitButton.disabled = true; // Disable submit button
                        // Track Facebook Pixel event for Lead/Registration success
                        // fbq tidak ada bila pixel dimatikan (kill-switch); jangan sampai memutus alur pendaftaran.
                        try { if (typeof fbq === 'function') { fbq('track', 'CompleteRegistration'); } } catch (e) {} // Event untuk tracking registrasi selesai
                    } else if (response.status === 429) {
                        // Jaringan (mis. WiFi venue) mengirim terlalu banyak permintaan sekaligus
                        response.json().then(data => alert(data.message || 'Terlalu banyak permintaan. Mohon tunggu sebentar lalu coba lagi.'))
                            .catch(() => alert('Terlalu banyak permintaan. Mohon tunggu sebentar lalu coba lagi.'));
                    } else {
                        alert('Terjadi kesalahan dalam pendaftaran');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('Terjadi kesalahan dalam pendaftaran');
                });
        }



        // Event listener untuk checkbox
        const checkbox = document.getElementById('agreeCheckbox');
        const submitButton = document.getElementById('submitButton');
        checkbox.addEventListener('change', function() {
            submitButton.disabled = !checkbox.checked;
        });

        // Modal close button event listener
        const closeModalButton = document.getElementById('closeModal');
        const notificationModal = document.getElementById('notificationModal');
        closeModalButton.addEventListener('click', () => {
            notificationModal.classList.add('hidden');
        });
    </script>
@endsection
