@extends('layouts.admin.main')
@section('content')
    
    <div class="card">
        <div class="card-header">
            <h5 class="card-title">Detail FB Ad</h5>
        </div>
        <div class="card-body">
            <h4>{{ $fbAd->title }}</h4>
            <p><strong>Link:</strong> <a href="{{ route('page.meta', ['link' => $fbAd->link]) }}" target="_blank">{{ $fbAd->link }}</a></p>
            <p><strong>Pixels:</strong> {{ $fbAd->pixels }}</p>
            <p><strong>Price:</strong> {{ $fbAd->price }}</p>
            @if($fbAd->image)
                <div>
                    <img src="{{ asset('image/fbadds/' . $fbAd->image) }}" alt="Image" style="max-width:300px;"/>
                </div>
            @endif
        </div>
        <div class="card-footer">
            <a href="{{ route('admin.fbAds.index') }}" class="btn btn-secondary">Kembali</a>
            <a href="{{ route('admin.fbAds.edit', $fbAd->id) }}" class="btn btn-primary">Edit</a>
        </div>
    </div>
@endsection
