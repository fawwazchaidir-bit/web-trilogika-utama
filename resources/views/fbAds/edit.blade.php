@extends('layouts.admin.main')
@section('style')
<link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
<style>
    body.theme-dark p {
        margin-bottom: 0rem;
        margin-top: 0;
    }
</style>
@endsection
@section('content')
<section class="section">
    <div class="card">
        <div class="card-header">
            <h4 class="card-title">Edit Program</h4>
        </div>
        <div class="card-body">
            <!-- Menampilkan flash message -->
            @if(session('success'))
                <div class="alert alert-success">
                    {{ session('success') }}
                </div>
            @endif
            @if(session('error'))
                <div class="alert alert-danger">
                    {{ session('error') }}
                </div>
            @endif

            <form id="form" action="{{ route('admin.fbAds.update', $fbAd->id) }}" method="POST" enctype="multipart/form-data">
                @csrf
                @method('PUT')
                <div class="row">
                    <div class="col-12">
                        <div class="form-group">
                            <label for="basicInput">Title</label>
                            <input type="text" value="{{ old('title', $fbAd->title) }}" name="title" class="form-control @error('title') is-invalid @enderror">
                            @error('title')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="col-12">
                        <table class="table">
                            <tr>
                                <td>
                                    <img src="{{ asset('/image/fbadds/' . $fbAd->image) }}" class="img-fluid" style="width: 25%;" alt="">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <div class="col-6">
                        <label for="basicInput">Image Program</label>
                        <input type="file" class="form-control @error('image') is-invalid @enderror" name="image">
                        @error('image')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="col-6">
                        <label for="basicInput">Price</label>
                        <input type="text" value="{{ old('price', $fbAd->price) }}" name="price" class="form-control @error('price') is-invalid @enderror">
                        @error('price')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="col-6">
                        <label for="basicInput">Link</label>
                        <input type="text" value="{{ old('link', $fbAd->link) }}" name="link" class="form-control @error('link') is-invalid @enderror">
                        @error('link')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="col-6">
                        <div class="form-group">
                            <label for="pixels">Pixel ID</label>
                            <input type="text" name="pixels"
                                class="form-control @error('pixels') is-invalid @enderror"
                                value="{{ old('pixels', $fbAd->pixels ?? '') }}">
                            @error('pixels')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="d-flex justify-content-end mt-3">
                        <button class="btn btn-primary me-2" id="submit-button" type="submit">Simpan</button>
                        <a class="btn btn-primary" href="{{ route('admin.fbAds.index') }}">Kembali</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>
@endsection
