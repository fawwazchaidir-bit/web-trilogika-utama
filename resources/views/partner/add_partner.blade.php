@extends('layouts.admin.main')

@section('content')
<section class="section">
    <div class="container-fluid">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h3>Add Partner</h3>
                <hr style="border: 2px solid #007bff;">
                 <div class="row g-4">
                        <div class="col-12">
                        <form action="{{ route('admin.partner.store') }}" method="POST" enctype="multipart/form-data">
                            @csrf
                            @if ($errors->any())
                            <div class="alert alert-danger">
                                <ul>
                                    @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                            @endif
                            <div class="row">
                                <div class="col-12">
                                    <div class="form-section">
                                        <label for="title" class="form-label">Title</label>
                                        <input type="text" class="form-control" name="title" id="title">
                                    </div>
                                </div>
                                <div class="col-12">
                                    <div class="form-section">
                                        <label for="image" class="form-label">Image</label>
                                        <input class="form-control" name="image" type="file" id="image">
                                        @error('image')
                                        <div class="alert alert-danger mt-2">
                                            {{ $message }}
                                        </div>
                                        @enderror
                                    </div>
                                </div>
                                <div class="col-12">
                                    <div class="form-section">
                                        <label for="content" class="form-label">Content</label>
                                        <input class="form-control" name="content" type="text" id="content">
                                        @error('content')
                                        <div class="alert alert-danger mt-2">
                                            {{ $message }}
                                        </div>
                                        @enderror
                                    </div>
                                </div>
                            </div><br>
                            <div class="d-flex justify-content-end mt-4 gap-2">
                                        <a href="{{ route('admin.partner.index') }}" class="btn btn-outline-secondary">
                                            Batal
                                        </a>
                                        <button type="submit" class="btn btn-primary px-4" id="submit-button">
                                            Simpan
                                        </button>
                            </div>

                            {{-- <button type="submit" class="btn btn-primary">Submit</button> --}}
                        </form>
                        </div>
                 </div>
            </div>
        </div>
    </div>
</section>
@endsection
