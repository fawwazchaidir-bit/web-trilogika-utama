@extends('layouts.admin.main')

@section('content')
<section class="section">
    <div class="container-fluid">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h3>Edit Partner</h3>
                <hr style="border: 2px solid #007bff;">
                 <div class="row g-4">
                        <div class="col-12">

                          <form id="form" action="{{ route('admin.partner.update', $partner->id) }}" method="POST" enctype="multipart/form-data">
                              @csrf
                              @method('PATCH')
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
                                    <label for="title" class="form-label">Title</label><br>
                                    <input type="text" class="form-control" name="title" id="title" value="{{ $partner->title}}">
                                  </div><br>
                                </div>
                              
                                  @if ($partner->image)
                                  <div class="col-12">
                                      <div class="form-section">
                                          <label>Foto Saat Ini</label><br>
                                          <img src="{{ asset('image/partner/' . $partner->image) }}"
                                              width="120"
                                              style="border-radius:8px">
                                      </div><br>
                                    </div>
                                  @endif
                                
                                <div class="col-12">
                                  <div class="form-section">
                                      <label for="image" class="form-label">Image</label> <br>
                                      <input class="form-control" name="image" type="file" id="image" value="{{ $partner->image}}">
                                      @error('title')
                                      <div class="alert alert-danger mt-2">
                                        {{ $message }}
                                      </div>
                                      @enderror
                                    </div><br>
                                </div>
                                <div class="col-12">
                                  <div class="form-section">
                                      <label for="content" class="form-label">Content</label>
                                      <input class="form-control" name="content" type="text" id="content" value="{{ $partner->content }}">
                                      @error('title')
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
