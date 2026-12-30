<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <link rel="stylesheet" href="{{ asset('assets/css/remixicon.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/style.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/storefront.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/feeder-theme.css') }}">

    @php
        $brandName = trim((string) ($brandName ?? 'Feeder')) ?: 'Feeder';
    @endphp

    @include('feeder::branding.head', [
        'portalName' => \Feeder\Core\Support\Branding\PortalBrand::STOREFRONT,
        'pageTitle' => trim($__env->yieldContent('title')) ?: ($brandName.' Storefront'),
    ])
</head>

<body class="bg-body-bg storefront">
    <div class="container-fluid storefront-shell">
        <div class="main-content d-flex flex-column">
            <header class="header-area bg-white mb-3 mb-md-4 rounded-10 border border-white storefront-header" id="header-area">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <a href="{{ url('/') }}" class="brand-link">
                        <span class="brand-name">{{ $brandName }}</span>
                    </a>
                    <span class="storefront-badge">
                        <i class="ri-truck-line"></i>
                        Cash on Delivery
                    </span>
                </div>
            </header>

            @yield('content')

            <div class="flex-grow-1"></div>

            <footer class="footer-area bg-white text-center rounded-10 rounded-bottom-0 storefront-footer">
                <p class="fs-14 text-body mb-0">
                    © {{ date('Y') }} <span class="text-secondary">{{ $brandName }}</span>
                    — Secure cash on delivery ordering
                </p>
            </footer>
        </div>
    </div>

    <script src="{{ asset('assets/js/bootstrap.bundle.min.js') }}"></script>
    <script src="{{ asset('assets/js/custom/storefront.js') }}"></script>
    @stack('scripts')
</body>

</html>
