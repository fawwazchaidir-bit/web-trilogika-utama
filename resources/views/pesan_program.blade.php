@extends('layouts.main')
@section('style')
<style>
  html,
  body {
    overflow-x: hidden;
  }

  footer {
    background-image: none;
    background-color: var(--bs-gray-900);
    background-position: center center;
    background-attachment: fixed;
    background-repeat: no-repeat;
    background-size: cover;
  }

  section.contact-us #contact input {
    color: #3d3d3d;
  }

  section.heading-page h2 {
    margin-top: 20px;
    margin-bottom: 20px;
    font-size: 36px;
    text-transform: uppercase;
    font-weight: 800;
    color: var(--bs-gray-900);
    letter-spacing: 1px;
  }

  section.meetings-page {
    background-image: none;
    background-color: var(--bs-gray-900);
    padding-top: 140px;
    padding-bottom: 0px
  }

  section.heading-page {
    background-color: var(--bs-gray-900);
    background-image: none;
    padding-top: 230px;
    padding-bottom: 110px;
    text-align: left;
  }

  section.contact-us {
    background-image: none;
    background-color: var(--bs-gray-900);
    padding: 140px 0px 0px 0px;
  }

  .meeting-single-item .down-content p.description {
    margin-top: 0px;
    padding-top: 0px;
    border-top: 1px solid #eee;
    margin-bottom: 0px;
    padding-bottom: 0px;
    border-bottom: 1px solid #eee;
  }

  .social {
    top: 5px;
    position: relative;
    margin: 0;
  }

  .list-unstyled {
    padding-left: 0;
    list-style: none;
  }

  .tiles {
    /* width: 1040px; */
    font-size: 0;
    text-align: center;
    /* position: absolute; */
    top: 50%;
    /* left: 50%; */
    /* transform: translate(-50%, -50%); */
  }

  .tiles .tile {
    display: inline-block;
    margin: 10px;
    text-align: left;
    opacity: 0.99;
    overflow: hidden;
    position: relative;
    border-radius: 3px;
    box-shadow: 0 0 20px 0 rgba(0, 0, 0, 0.05);
  }

  .tiles .tile:before {
    content: "";
    background: linear-gradient(to bottom, rgba(0, 0, 0, 0) 0%, rgba(0, 0, 0, 0.8) 100%);
    width: 100%;
    height: 50%;
    opacity: 0;
    position: absolute;
    top: 100%;
    left: 0;
    z-index: 2;
    transition-property: top, opacity;
    transition-duration: 0.3s;
  }

  .tiles .tile img {
    display: block;
    max-width: 100%;
    backface-visibility: hidden;
    -webkit-backface-visibility: hidden;
  }

  .tiles .tile .details {
    font-size: 16px;
    padding: 20px;
    color: #fff;
    position: absolute;
    bottom: 0;
    left: 0;
    z-index: 3;
  }

  .tiles .tile .details span {
    display: block;
    opacity: 0;
    position: relative;
    top: 100px;
    transition-property: top, opacity;
    transition-duration: 0.3s;
    transition-delay: 0s;
  }

  .tiles .tile .details .title {
    line-height: 1;
    font-weight: 600;
    font-size: 18px;
  }

  .tiles .tile .details .info {
    line-height: 1.2;
    margin-top: 5px;
    font-size: 12px;
    font-weight: 300;
    color: #dee2e6;
  }

  .tiles .tile:focus:before,
  .tiles .tile:focus span,
  .tiles .tile:hover:before,
  .tiles .tile:hover span {
    opacity: 1;
  }

  .tiles .tile:focus:before,
  .tiles .tile:hover:before {
    top: 50%;
  }

  .tiles .tile:focus span,
  .tiles .tile:hover span {
    top: 0;
  }

  .tiles .tile:focus .title,
  .tiles .tile:hover .title {
    transition-delay: 0.15s;
  }

  .tiles .tile:focus .info,
  .tiles .tile:hover .info {
    transition-delay: 0.25s;
  }

  section.contact-us #contact select {
    width: 100%;
    height: 40px;
    border-radius: 20px;
    background-color: #f7f7f7;
    outline: none;
    border: none;
    box-shadow: none;
    font-size: 13px;
    font-weight: 500;
    color: #7a7a7a;
    padding: 0px 15px;
    margin-bottom: 30px;
  }

  section.contact-us #contact input {
    width: 100%;
    height: 40px;
    border-radius: 20px;
    background-color: #f7f7f7;
    outline: none;
    border: none;
    box-shadow: none;
    font-size: 13px;
    font-weight: 500;
    color: #7a7a7a;
    padding: 0px 15px;
    margin-bottom: 30px;
  }
  section.contact-us #contact input[type="radio"] {
    width: unset;
    height: 40px;
    border-radius: 20px;
    background-color: #f7f7f7;
    outline: none;
    border: none;
    box-shadow: none;
    font-size: 13px;
    font-weight: 500;
    color: #7a7a7a;
    padding: 0px 15px;
    margin-bottom: 30px;
  }

  .text-template {
    font-size: 13px;
    font-weight: 500;
    color: #7a7a7a;
  }

  section.contact-us #contact textarea {
    color: #3d3d3d;
  }

  section.contact-us #contact select {
    color: #3d3d3d;
  }

  /* Untuk layar berukuran lebih kecil dari 768px (biasanya tablet atau smartphone) */
@media (max-width: 768px) {
  .profesi {
    margin-top: 40px;
  }
}


</style>
@endsection
@section('content')


<section class="contact-us" id="contact">
  <div class="container">
    <div class="row">
      <div class="col-lg-12 align-self-center">
        <div class="row">
          <div class="col-lg-12">
            <form id="contact" action="{{ route('pesan.program.store') }}" method="POST">
              @csrf
              <div class="row">
                <div class="col-lg-12">
                  <h2 class="fs-2 mt-3">{{$program->title}}</h2>
                </div>
                @if ($errors->any())
                <div class="alert alert-danger">
                  <ul>
                    @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                    @endforeach
                  </ul>
                </div>
                @endif
                <div class="col-lg-6">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Nama <small>(Full Name)</small>*</label>
                    <input name="nama" type="text" id="nama" placeholder="Ex : Dr. Sri Mulyani, M.Sc" required="">
                  </fieldset>
                </div>
                <div class="col-lg-6">
                  <fieldset>
                    <label for="" class="text-dark ps-3">E-mail*</label>
                    <input name="email" type="text" id="email" pattern="[^ @]*@[^ @]*"
                      placeholder="Ex: trxxxxxx12@gmail.com" required="">
                  </fieldset>
                </div>
                <div class="col-lg-4">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Nomor Telepon <small>(Phone Number)</small>*</label>
                    <input name="no_hp" type="text" id="subject" placeholder="0812xxxxxxxxx | max: 13 digit"
                      required="">
                  </fieldset>
                </div>
                <div class="col-lg-4">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Tempat Lahir <small>(Place of Birth)</small>*</label>
                    <input name="tempat_lahir" type="text" id="subject" placeholder="Ex: Jakarta" required="">
                  </fieldset>
                </div>
                <div class="col-lg-4">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Tanggal Lahir <small>(Date of Birth)</small>*</label>
                    <input name="tgl_lahir" type="date" id="subject" placeholder="12/10/1999*" required="">
                  </fieldset>
                </div>
                <div class="col-lg-4">
                  <label class="text-dark ps-3">Jenis kelamin <small>(Sex)</small>*</label>
                  <div class="ps-2">
                    <input type="radio" class="btn-check" name="jenis_kelamin" id="option1" value="laki-laki">
                    <label class="btn btn-outline-secondary rounded" for="option1">Laki-laki <br> <small>(Male)</small></label>
                    <input type="radio" class="btn-check" name="jenis_kelamin" id="option2" value="perempuan">
                    <label class="btn btn-outline-secondary rounded" for="option2">Perempuan <br>  <small>(Famale)</small></label>
                  </div>
                </div>
                <div class="col-lg-4">
                  <fieldset>
                    <label for="" class="profesi text-dark ps-3">Profesi <small>(Profession)</small>*</label>
                    <input name="profesi" type="text" id="profesi"
                      placeholder="Pelajar/Mahasiswa/dosen/instruktur/Lainya..." required="">
                  </fieldset>
                </div>
                <div class="col-lg-4">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Perusahaan / Organisasi <small>(Company)</small>*</label>
                    <input name="instansi" type="text" id="instansi" placeholder="Jawaban Anda..." required="">
                  </fieldset>
                </div>
                <hr>
                <div class="col-lg-6">
                  <fieldset>
                    <label for="alamat" class="text-dark ps-3">Alamat KTP / Paspor <small>(Registered Address)</small>*</label>
                    <textarea name="alamat_ktp" type="text" class="form-control" id="alamat"
                      placeholder="Alamat tempat tinggal..." required="" style="height: 100px;"></textarea>
                  </fieldset>
                </div>
                <div class="col-lg-6">
                  <fieldset>
                    <label for="alamat" class="text-dark ps-3">Alamat Domisili <small>(Current Address)</small>*</label>
                    <textarea name="alamat_domisili" type="text" class="form-control" id="alamat"
                      placeholder="Alamat tempat tinggal..." required="" style="height: 100px;"></textarea>
                  </fieldset>
                </div>
                <div class="col-lg-6">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Pendidikan Terakhir <small>(Educational Background)</small>*</label>
                    <select class="form-select" name="pendidikan" id="" required>
                      <option value="">Pilih...</option>
                      <option value="SMA">SMA</option>
                      <option value="SMK">SMK</option>
                      <option value="D1">D1</option>
                      <option value="D2">D2</option>
                      <option value="D3">D3</option>
                      <option value="D4">D4</option>
                      <option value="S1">S1</option>
                      <option value="S2">S2</option>
                      <option value="S3">S3</option>
                    </select>
                  </fieldset>
                </div>
                <div class="col-lg-6">
                  <fieldset>
                    <label for="" class="text-dark ps-3">Nama Sekolah / Universitas <small>(School / University)</small>*</label><br>
                    <input name="nama_sekolah" type="text" id="" placeholder="Universitas..." required="">
                  </fieldset>
                </div>
                <div class="col-lg-12">
                  <label for="program" class="text-dark ps-3">Program</label>
                  <input type="text" class="text-dark" id="" value="{{ $program->title }}" disabled>
                  <input type="hidden" name="id_program" value="{{ $program->id }}">
                </div>
                {{-- <div class="col-lg-6 mb-3">
                  <label for="harga" class="text-dark ps-3">Investasi <small>(price)</small>*</label><br>
                  <div class="row g-2">
                    <div class="col-12 col-md-5">
                      @if ($program->harga_dp > 100)
                        <input type="radio" class="btn-check" name="harga" id="harga1" value="DP" required>
                        <label class="btn btn-outline-danger rounded" for="harga1">Rp {{number_format($program->harga_dp,0,',','.')}} <br><small>DOWN PAYMENT/DP</small></label>
                        @endif
                      </div>
                      <div class="col-12 col-md-2 my-auto pt-2">
                        <span class="mx-2 text-danger">Atau</span>
                      </div>
                    <div class="col-12 col-md-5 border">
                      <input type="radio" class="btn-check" name="harga" id="harga2" value="FULL" required>
                      <label class="btn btn-outline-danger rounded" for="harga2">Rp {{ number_format($program->harga, 0, ',', '.') }} <br><small>FULL PAYMENT</small></label>
                    </div>
                    
                  </div>

                </div> --}}
                <label for="harga" class="text-dark ps-3">Investasi <small>(price)</small>*</label><br>
                <div class="row g-2">
                  <div class="d-grid gap-2 col-12 col-md-5">
                    <input type="radio" class="btn-check" name="harga" id="harga2" value="FULL">
                    <label class="btn btn-outline-danger" for="harga2">Rp {{ number_format($program->harga, 0, ',', '.') }} <br>FULL PAYMENT</label>
                  </div>
                  @if ($program->harga_dp > 100)
                  <div class="col-12 col-md-2 text-center my-auto pt-2 fw-bold text-danger">
                    Atau
                  </div>
                  <div class="d-grid col-12 col-md-5">
                    <input type="radio" class="btn-check" name="harga" id="harga1" value="DP">
                    <label class="btn btn-outline-danger" for="harga1">Rp {{number_format($program->harga_dp,0,',','.')}} <br>DOWN PAYMENT/DP</label>
                  </div>
                  @endif
                 
                </div>
              </div>
                <hr>
                <div class="col-lg-12">
                  <fieldset>
                    <button type="submit" id="form-submit" class="button">DAFTAR</button>
                  </fieldset>
                </div>
                <div class="col-lg-12">
                  <p class="text-template mt-3">*) Harus di isi<br>
                    **) Jika anda sudah menyelesaikan pendaftaran, mohon menunggu konfirmasi dari <b>Admin</b> kami
                    <small class="text-danger">maksimal 1 x 24 jam</small> ! Terimakasih
                  </p>
                </div>

              </div>
            </form>
          </div>
        </div>
      </div>

    </div>
  </div>
</section>
@endsection
