@extends('layouts.app')

@section('title', 'Product unavailable | Feeder')

@section('content')
    <div class="main-content-container overflow-hidden mb-3 mb-md-4">
        <div class="card bg-white p-4 p-md-5 rounded-10 border border-white text-center">
            <div class="mb-3">
                <i class="ri-error-warning-line fs-40 text-secondary"></i>
            </div>
            <h1 class="fs-24 fw-semibold mb-2">Product unavailable</h1>
            <p class="fs-15 text-body mb-0">
                {{ $message ?? 'This product link is invalid or no longer available.' }}
            </p>
        </div>
    </div>
@endsection
