@include('layouts.admin.header')
<div id="app">
    <!-- sidebar -->
    @include('layouts.admin.sidebar')
    <!-- end sidebar -->
    <div id="main">
        <header class="mb-3">
            <a href="#" class="burger-btn d-block d-xl-none">
                <i class="bi bi-justify fs-3"></i>
            </a>
        </header>

        @include('partials.flash-akun-google')
        @include('partials.flash-peringatan')
        @php($isiHalaman = $__env->yieldContent('content'))
        @include('partials.admin-error-global', ['isiHalaman' => $isiHalaman])
        {!! $isiHalaman !!}

        <footer>
            <div class="footer clearfix mb-0 text-muted">
                <div class="float-start">
                    <p>{{ now()->year }} &copy; Trilogika Edutama</p>
                </div>
                <div class="float-end">
                    <p>with <span class="text-danger"><i class="bi bi-heart"></i></span> by <a
                            href="https://trilogikaedutama.id">TE</a></p>
                </div>
            </div>
        </footer>
    </div>
</div>
@include('layouts.admin.footer')