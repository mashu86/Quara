<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Admin Dashboard - ' . $siteName)</title>
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <!-- Favicon / Shop Icon -->
    <link rel="icon" href="{{ $siteFaviconUrl }}">
    <link rel="shortcut icon" href="{{ $siteFaviconUrl }}">

    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">

    <script>
        window.openAdminSidebar = function() {
            const sidebar = document.getElementById('adminSidebar');
            const overlay = document.getElementById('sidebarOverlay');
            if (sidebar) sidebar.classList.add('show');
            if (overlay) {
                overlay.style.display = 'block';
                setTimeout(function() { overlay.classList.add('show'); }, 10);
            }
            document.body.style.overflow = 'hidden';
        };

        window.closeAdminSidebar = function() {
            const sidebar = document.getElementById('adminSidebar');
            const overlay = document.getElementById('sidebarOverlay');
            if (sidebar) sidebar.classList.remove('show');
            if (overlay) {
                overlay.classList.remove('show');
                setTimeout(function() {
                    if (overlay && !overlay.classList.contains('show')) {
                        overlay.style.display = 'none';
                    }
                }, 300);
            }
            document.body.style.overflow = '';
        };

        window.toggleAdminSidebar = function(e) {
            if (e) {
                if (typeof e.stopPropagation === 'function') e.stopPropagation();
                if (typeof e.preventDefault === 'function') e.preventDefault();
            }
            const sidebar = document.getElementById('adminSidebar');
            if (sidebar && sidebar.classList.contains('show')) {
                window.closeAdminSidebar();
            } else {
                window.openAdminSidebar();
            }
        };
    </script>

    <style>
        :root {
            --qw-gold: #D4AF37;
            --qw-gold-dark: #996515;
            --qw-black: #0D0D0E;
            --qw-sidebar-bg: #141416;
            --qw-light-bg: #F5F5F8;
        }

        body {
            font-family: 'Outfit', -apple-system, BlinkMacSystemFont, sans-serif;
            background-color: var(--qw-light-bg);
            color: #222225;
            letter-spacing: 0.2px;
        }

        h1, h2, h3, h4, h5, .brand-header {
            font-family: 'Playfair Display', Georgia, serif;
        }

        /* Global Mobile Headings Scaling (Force h1, h2, h3, h4 to render small as h5 size on mobile) */
        @media (max-width: 576px) {
            h1, .h1, h2, .h2, h3, .h3, h4, .h4 { font-size: 0.95rem !important; line-height: 1.25 !important; }
            h5, .h5 { font-size: 0.90rem !important; }
            h6, .h6 { font-size: 0.82rem !important; }
            .fs-1, .fs-2, .fs-3, .fs-4 { font-size: 0.95rem !important; }
            .display-1, .display-2, .display-3, .display-4, .display-5, .display-6 { font-size: 1.0rem !important; }
            .card-header h1, .card-header h2, .card-header h3, .card-header h4, .card-header h5, .card-header h6 {
                font-size: 0.88rem !important;
            }
        }

        /* Ensure modal content & body have solid non-transparent background */
        .modal-content {
            background-color: #ffffff !important;
        }
        .modal-body:not(.bg-dark):not(.bg-secondary):not(.bg-primary):not(.bg-success):not(.bg-danger):not(.bg-warning):not(.bg-info) {
            background-color: #ffffff !important;
        }

        /* Global Mobile Modal Centering Fix */
        @media (max-width: 576px) {
            .modal-dialog-centered {
                min-height: calc(100vh - 1rem) !important;
                min-height: calc(100dvh - 1rem) !important;
                display: flex !important;
                align-items: center !important;
                justify-content: center !important;
                margin: 0.5rem auto !important;
            }
        }

        /* Sidebar Styling */
        .admin-sidebar {
            width: 260px;
            background-color: var(--qw-sidebar-bg);
            height: 100vh;
            display: flex;
            flex-direction: column;
            color: #CCCCCC;
            position: fixed;
            top: 0;
            left: 0;
            z-index: 1030;
            transition: all 0.3s ease;
            box-shadow: 4px 0 20px rgba(0, 0, 0, 0.15);
        }

        .admin-sidebar .brand-header {
            padding: 22px 20px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            background-color: #0D0D0E;
            flex-shrink: 0;
        }

        .admin-sidebar-nav {
            flex: 1;
            overflow-y: auto;
            overflow-x: hidden;
            padding-bottom: 20px;
        }

        /* Custom Subtle Scrollbar */
        .admin-sidebar-nav::-webkit-scrollbar {
            width: 4px;
        }
        .admin-sidebar-nav::-webkit-scrollbar-track {
            background: rgba(0, 0, 0, 0.2);
        }
        .admin-sidebar-nav::-webkit-scrollbar-thumb {
            background: var(--qw-gold);
            border-radius: 4px;
        }

        .admin-sidebar .nav-link {
            color: #AAAAAA;
            padding: 12px 20px;
            font-weight: 500;
            border-left: 4px solid transparent;
            transition: all 0.25s ease;
            letter-spacing: 0.3px;
        }

        .admin-sidebar .nav-link:hover, .admin-sidebar .nav-link.active {
            color: #FFFFFF;
            background: linear-gradient(90deg, rgba(212, 175, 55, 0.18) 0%, rgba(212, 175, 55, 0.02) 100%);
            border-left-color: var(--qw-gold);
        }

        .admin-sidebar .nav-heading {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 1.2px;
            color: var(--qw-gold);
            padding: 18px 20px 6px;
            font-weight: 700;
        }

        /* Main Content wrapper */
        .admin-main {
            margin-left: 260px;
            min-height: 100vh;
            transition: all 0.3s ease;
        }

        .admin-topbar {
            background-color: #FFFFFF;
            border-bottom: 1px solid #E6E6EC;
            padding: 16px 32px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.02);
        }

        .badge-notification {
            background-color: #DC3545;
            color: #FFF;
            font-size: 0.7rem;
            border-radius: 50px;
            padding: 3px 7px;
        }

        /* Card Styling */
        .stat-card {
            background: #FFFFFF;
            border-radius: 16px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            padding: 22px;
            box-shadow: 0 6px 20px rgba(0, 0, 0, 0.04);
            transition: transform 0.25s ease, box-shadow 0.25s ease;
        }
        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.07);
        }
        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
        }

        @media (max-width: 991.98px) {
            .admin-sidebar { 
                margin-left: -260px !important; 
                z-index: 1050 !important; 
                transition: margin-left 0.3s ease-in-out !important;
            }
            .admin-sidebar.show { 
                margin-left: 0 !important; 
                box-shadow: 6px 0 25px rgba(0, 0, 0, 0.4) !important;
            }
            .admin-main { 
                margin-left: 0 !important; 
            }
            .sidebar-overlay {
                z-index: 1045 !important;
            }
        }

        .sidebar-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background: rgba(0, 0, 0, 0.5);
            z-index: 1035;
            display: none;
            opacity: 0;
            transition: opacity 0.3s ease;
        }
        .sidebar-overlay.show {
            display: block;
            opacity: 1;
        }

        /* Global Mobile Table Responsive Styles for All Admin Pages */
        @media (max-width: 767.98px) {
            .table th {
                font-size: 0.76rem !important;
                padding: 0.45rem 0.5rem !important;
                text-transform: uppercase;
                letter-spacing: 0.3px;
                white-space: nowrap;
            }
            .table td {
                font-size: 0.78rem !important;
                padding: 0.45rem 0.5rem !important;
            }
            .table h6, .table .h6, .table h5, .table .h5 {
                font-size: 0.82rem !important;
                margin-bottom: 0 !important;
            }
            .table code {
                font-size: 0.75rem !important;
            }
            .table .badge {
                font-size: 0.70rem !important;
                padding: 0.25rem 0.45rem !important;
            }
            .table .btn-sm {
                font-size: 0.74rem !important;
                padding: 0.2rem 0.45rem !important;
            }
            .table .small, .table small {
                font-size: 0.72rem !important;
            }
        }

        /* Admin Pagination Mobile Alignment & Styling */
        .pagination {
            margin-bottom: 0;
            gap: 4px;
        }
        .page-item .page-link {
            color: var(--qw-black);
            border-radius: 8px !important;
            padding: 0.35rem 0.75rem;
            font-size: 0.82rem;
            font-weight: 500;
            border: 1px solid #E2E8F0;
        }
        .page-item.active .page-link {
            background-color: var(--qw-gold) !important;
            border-color: var(--qw-gold) !important;
            color: #000000 !important;
            font-weight: 700;
        }
        .page-item.disabled .page-link {
            color: #A0AEC0;
            background-color: #F7FAFC;
        }
        @media (max-width: 575.98px) {
            .admin-topbar {
                padding: 8px 12px !important;
            }
            .admin-topbar #sidebarToggle {
                padding: 0.25rem 0.45rem !important;
            }
            .admin-topbar #sidebarToggle i {
                font-size: 0.95rem !important;
            }
            .admin-topbar .dropdown-toggle {
                padding: 0.25rem 0.6rem !important;
                font-size: 0.75rem !important;
            }
            .admin-topbar .dropdown-toggle i {
                font-size: 0.75rem !important;
            }
            .admin-topbar .fa-bell {
                font-size: 1.05rem !important;
            }
            .notif-dropdown-menu {
                width: 290px !important;
                max-width: 88vw !important;
            }
            .notif-dropdown-menu .notif-header-title {
                font-size: 0.78rem !important;
            }
            .notif-dropdown-menu .notif-item-title {
                font-size: 0.75rem !important;
            }
            .notif-dropdown-menu .notif-item-msg {
                font-size: 0.68rem !important;
            }
            .notif-dropdown-menu .notif-item-time {
                font-size: 0.64rem !important;
            }
            .notif-dropdown-menu .notif-footer-link {
                font-size: 0.72rem !important;
            }
            .pagination {
                justify-content: center;
                font-size: 0.76rem;
            }
            .page-item .page-link {
                padding: 0.25rem 0.5rem;
                font-size: 0.75rem;
            }
        }
    </style>
    @yield('styles')
</head>
<body>

    <!-- Mobile Sidebar Backdrop Overlay -->
    <div class="sidebar-overlay d-lg-none" id="sidebarOverlay" onclick="window.closeAdminSidebar()"></div>

    <!-- Admin Sidebar -->
    <aside class="admin-sidebar" id="adminSidebar">
        <div class="brand-header d-flex justify-content-between align-items-center px-3 px-lg-4">
            <a href="{{ route('admin.dashboard') }}">
                <img src="{{ $siteLogoUrl }}" alt="{{ $siteName }}" style="max-height: 42px; max-width: 190px; object-fit: contain;">
            </a>
            <button type="button" class="btn text-white p-1 d-lg-none border-0 shadow-none fs-5" id="sidebarCloseBtn" onclick="window.closeAdminSidebar()" title="Close Menu">
                <i class="fa-solid fa-xmark text-warning"></i>
            </button>
        </div>

        <nav class="mt-3 admin-sidebar-nav">
            <div class="px-3 pb-2 position-sticky top-0" style="z-index: 2; background: var(--qw-sidebar-bg);">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-dark text-warning border-secondary"><i class="fa-solid fa-magnifying-glass"></i></span>
                    <input type="search" id="adminMenuSearch" class="form-control bg-dark text-white border-secondary" placeholder="Search menus..." aria-label="Search admin menus" autocomplete="off">
                </div>
            </div>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a href="{{ route('admin.dashboard') }}" class="nav-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
                        <i class="fa-solid fa-chart-line me-2 text-gold"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.available-products.index') }}" class="nav-link {{ request()->routeIs('admin.available-products.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-store me-2 text-success"></i> Available Products
                    </a>
                </li>

                <li class="nav-item">
                    <a href="{{ route('luckywinner.index') }}" class="nav-link">
                        <i class="fa-solid fa-gift me-2 text-gold"></i> Lucky Winner
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.luckywinner.history') }}" class="nav-link {{ request()->routeIs('admin.luckywinner.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-trophy me-2 text-gold"></i> Lucky Winner History
                    </a>
                </li>
                <li class="nav-heading">Catalog Management</li>
                <li class="nav-item">
                    <a href="{{ route('admin.categories.index') }}" class="nav-link {{ request()->routeIs('admin.categories.index', 'admin.categories.create', 'admin.categories.edit', 'admin.categories.products') ? 'active' : '' }}">
                        <i class="fa-solid fa-layer-group me-2"></i> Category Master
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.categories.merge') }}" class="nav-link {{ request()->routeIs('admin.categories.merge') || request()->routeIs('admin.categories.merge.store') ? 'active' : '' }}">
                        <i class="fa-solid fa-code-merge me-2"></i> Merge Category
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.categories.move-products') }}" class="nav-link {{ request()->routeIs('admin.categories.move-products*') ? 'active' : '' }}">
                        <i class="fa-solid fa-right-left me-2"></i> Move Active Products
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.categories.merge-report') }}" class="nav-link {{ request()->routeIs('admin.categories.merge-report') ? 'active' : '' }}">
                        <i class="fa-solid fa-file-lines me-2"></i> Category Merge Report
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.products.index') }}" class="nav-link {{ request()->routeIs('admin.products.index') || request()->routeIs('admin.products.create') || request()->routeIs('admin.products.edit') ? 'active' : '' }}">
                        <i class="fa-solid fa-shirt me-2"></i> Product Master
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.products.booked') }}" class="nav-link {{ request()->routeIs('admin.products.booked') ? 'active' : '' }}">
                        <i class="fa-solid fa-user-lock me-2 text-warning"></i> Booked Products
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.products.booked-conflicts') }}" class="nav-link {{ request()->routeIs('admin.products.booked-conflicts') ? 'active' : '' }}">
                        <i class="fa-solid fa-wrench me-2 text-warning"></i> Booked Conflict Resolver
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.display-order.index') }}" class="nav-link {{ request()->routeIs('admin.display-order.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-arrows-up-down-left-right me-2 text-warning"></i> Display & Sorting
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.offer-sale.index') }}" class="nav-link {{ request()->routeIs('admin.offer-sale.*') || request()->routeIs('admin.bulk-combo-offer.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-tags me-2 text-warning"></i> Offer Sale
                    </a>
                </li>
                <li class="nav-item"><a href="{{ route('admin.master-coupons.index') }}" class="nav-link {{ request()->routeIs('admin.master-coupons.*') ? 'active' : '' }}"><i class="fa-solid fa-ticket me-2 text-warning"></i> Master Coupon</a></li>
                <li class="nav-item">
                    <a href="{{ route('admin.district-offers.index') }}" class="nav-link {{ request()->routeIs('admin.district-offers.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-location-dot me-2 text-warning"></i> District Offers
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.size-guide.index') }}" class="nav-link {{ request()->routeIs('admin.size-guide.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-ruler-combined me-2 text-info"></i> Size Guide Master
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.shipping-policies.index') }}" class="nav-link {{ request()->routeIs('admin.shipping-policies.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-truck-ramp-box me-2"></i> Delivery Price Master
                    </a>
                </li>

                <li class="nav-heading">Orders & Offline Sales</li>
                <li class="nav-item">
                    <a href="{{ route('admin.bulk-labels.index') }}" class="nav-link {{ request()->routeIs('admin.bulk-labels.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-print me-2"></i> Bulk Mini Labels
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.courier-addresses.index') }}" class="nav-link {{ request()->routeIs('admin.courier-addresses.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-address-book me-2"></i> Courier Addresses
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.bulk-article.index') }}" class="nav-link {{ request()->routeIs('admin.bulk-article.index', 'admin.bulk-article.upload', 'admin.bulk-article.parse', 'admin.bulk-article.match', 'admin.bulk-article.save') ? 'active' : '' }}">
                        <i class="fa-solid fa-barcode me-2"></i> Bulk Article Number
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.bulk-article.unmapped') }}" class="nav-link {{ request()->routeIs('admin.bulk-article.unmapped*') ? 'active' : '' }}">
                        <i class="fa-solid fa-file-excel me-2"></i> Not Mapped Excel Sheet
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.bulk-article.history') }}" class="nav-link {{ request()->routeIs('admin.bulk-article.history', 'admin.bulk-article.edit', 'admin.bulk-article.update') ? 'active' : '' }}">
                        <i class="fa-solid fa-clock-rotate-left me-2"></i> Article / Tracking History
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.orders.index') }}" class="nav-link {{ request()->routeIs('admin.orders.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-receipt me-2"></i> My Sales
                        @if(($unreadOrderCount ?? 0) > 0)
                            <span class="badge bg-danger text-white ms-auto fw-bold">{{ $unreadOrderCount }}</span>
                        @endif
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.manual-sales.index') }}" class="nav-link {{ request()->routeIs('admin.manual-sales.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-store me-2"></i> Offline Sales
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.order-operations.index') }}" class="nav-link {{ request()->routeIs('admin.order-operations.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-rotate-left me-2 text-warning"></i> Order Adjustments
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.payment-discrepancies.index') }}" class="nav-link {{ request()->routeIs('admin.payment-discrepancies.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-scale-balanced me-2 text-warning"></i> Razorpay Discrepancies
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.daily-journal.index') }}" class="nav-link {{ request()->routeIs('admin.daily-journal.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-calendar-check me-2 text-info"></i> Daily Journal
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.profit-prediction.index') }}" class="nav-link {{ request()->routeIs('admin.profit-prediction.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-chart-line me-2 text-success"></i> Profit Prediction
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.notifications.index') }}" class="nav-link {{ request()->routeIs('admin.notifications.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-bell me-2"></i> Notifications
                        @if(($unreadCount ?? 0) > 0)
                            <span class="badge-notification ms-auto">{{ $unreadCount }}</span>
                        @endif
                    </a>
                </li>

                <li class="nav-heading">Accounts & Financials</li>
                <li class="nav-item">
                    <a href="{{ route('admin.capitals.index') }}" class="nav-link {{ request()->routeIs('admin.capitals.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-building-columns me-2 text-warning"></i> Capital Investments
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.employees.index') }}" class="nav-link {{ request()->routeIs('admin.employees.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-users-gear me-2 text-info"></i> Employee Master
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.salary-master.index') }}" class="nav-link {{ request()->routeIs('admin.salary-master.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-money-bill-transfer me-2 text-warning"></i> Salary Master
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.incomes.index') }}" class="nav-link {{ request()->routeIs('admin.incomes.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-hand-holding-dollar me-2 text-success"></i> Additional Incomes
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.expenses.index') }}" class="nav-link {{ request()->routeIs('admin.expenses.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-wallet me-2"></i> Expenses
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.contractual-posts.index') }}" class="nav-link {{ request()->routeIs('admin.contractual-posts.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-envelopes-bulk me-2 text-warning"></i> Contractual Post
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.reports.profit-loss') }}" class="nav-link {{ request()->routeIs('admin.reports.profit-loss') ? 'active' : '' }}">
                        <i class="fa-solid fa-chart-pie me-2"></i> Profit & Loss Report
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.reports.refunded-products') }}" class="nav-link {{ request()->routeIs('admin.reports.refunded-products') ? 'active' : '' }}">
                        <i class="fa-solid fa-box-open me-2 text-danger"></i> Product Refund Report
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.reports.available-stock') }}" class="nav-link {{ request()->routeIs('admin.reports.available-stock') ? 'active' : '' }}">
                        <i class="fa-solid fa-boxes-stacked me-2 text-success"></i> Available Stock
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.reports.duplicate-paid-products') }}" class="nav-link {{ request()->routeIs('admin.reports.duplicate-paid-products') ? 'active' : '' }}">
                        <i class="fa-solid fa-triangle-exclamation me-2 text-warning"></i> Duplicate Paid Products
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.reports.razorpay-charges') }}" class="nav-link {{ request()->routeIs('admin.reports.razorpay-charges') ? 'active' : '' }}">
                        <i class="fa-brands fa-credit-card me-2"></i> Razorpay Charges Report
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.settings.index') }}" class="nav-link {{ request()->routeIs('admin.settings.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-gear me-2"></i> Master Settings
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.credential-details.index') }}" class="nav-link {{ request()->routeIs('admin.credential-details.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-lock-open me-2 text-warning"></i> Encrypt / Decrypt
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.gemini-keys.index') }}" class="nav-link {{ request()->routeIs('admin.gemini-keys.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-key me-2 text-warning"></i> Gemini API Keys
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.payment-check.index') }}" class="nav-link {{ request()->routeIs('admin.payment-check.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-credit-card me-2"></i> Razorpay Payment Check
                    </a>
                </li>

                <li class="nav-heading">Site Content</li>
                <li class="nav-item">
                    <a href="{{ route('admin.home-content.index') }}" class="nav-link {{ request()->routeIs('admin.home-content.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-sliders me-2"></i> Home Main Content
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.home-carousel.index') }}" class="nav-link {{ request()->routeIs('admin.home-carousel.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-images me-2"></i> Home Carousel Master
                    </a>
                </li>
                <li class="nav-item">
                    <a href="{{ route('admin.social-media.index') }}" class="nav-link {{ request()->routeIs('admin.social-media.*') ? 'active' : '' }}">
                        <i class="fa-brands fa-whatsapp me-2"></i> Social Media Master
                    </a>
                </li>

                <li class="nav-heading">Account</li>
                <li class="nav-item">
                    <a href="{{ route('home') }}" target="_blank" class="nav-link">
                        <i class="fa-solid fa-globe me-2"></i> View Customer Site
                    </a>
                </li>
                <li class="nav-item">
                    <button type="button" class="nav-link border-0 bg-transparent text-start w-100" data-bs-toggle="modal" data-bs-target="#changePasswordModal">
                        <i class="fa-solid fa-key me-2 text-warning"></i> Change Password
                    </button>
                </li>
                <li class="nav-item">
                    <form action="{{ route('admin.logout') }}" method="POST">
                        @csrf
                        <button type="submit" class="nav-link border-0 bg-transparent text-danger w-100 text-start">
                            <i class="fa-solid fa-right-from-bracket me-2"></i> Logout
                        </button>
                    </form>
                </li>
            </ul>
            <div id="adminMenuNoResults" class="small text-center text-white-50 px-3 py-4 d-none">No matching menus</div>
        </nav>
    </aside>

    <!-- Admin Main Wrapper -->
    <div class="admin-main">
        <!-- Topbar -->
        <header class="admin-topbar d-flex justify-content-between align-items-center">
            <button class="btn btn-light d-lg-none border shadow-sm px-2.5 py-1.5" type="button" id="sidebarToggle" aria-label="Toggle Sidebar Navigation">
                <i class="fa-solid fa-bars fs-5 text-dark"></i>
            </button>

            <h5 class="mb-0 font-bold d-none d-sm-block">{{ $siteName }} <span class="badge bg-dark ms-2 fw-normal">Admin Panel</span></h5>

            <div class="d-flex align-items-center gap-3">
                <div class="dropdown">
                    <a href="#" class="position-relative text-dark fs-5 p-2 d-inline-block text-decoration-none" data-bs-toggle="dropdown" aria-expanded="false" title="Notifications">
                        <i class="fa-solid fa-bell"></i>
                        @if($unreadCount > 0)
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.65rem;">
                                {{ $unreadCount }}
                            </span>
                        @endif
                    </a>
                    <div class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 p-0 mt-2 notif-dropdown-menu" style="width: 330px; max-width: 90vw;">
                        <div class="p-2.5 p-sm-3 bg-light border-bottom d-flex align-items-center justify-content-between rounded-top-4">
                            <span class="fw-bold text-dark small notif-header-title"><i class="fa-solid fa-bell me-1 text-warning"></i> Notifications</span>
                            @if($unreadCount > 0)
                                <div class="d-flex align-items-center gap-1.5">
                                    <span class="badge bg-danger rounded-pill" style="font-size: 0.7rem;">{{ $unreadCount }} New</span>
                                    <form action="{{ route('admin.notifications.mark-all-read') }}" method="POST" class="m-0 p-0">
                                        @csrf
                                        <button type="submit" class="btn btn-link btn-sm text-decoration-none text-muted p-0 ms-1" style="font-size: 0.68rem;" title="Mark all notifications as read">
                                            <i class="fa-solid fa-check-double text-success"></i> Clear
                                        </button>
                                    </form>
                                </div>
                            @endif
                        </div>
                        <div class="list-group list-group-flush overflow-auto" style="max-height: 280px;">
                            @forelse($recentNotifications as $notif)
                                <form action="{{ route('admin.notifications.read', $notif->id) }}" method="POST" class="m-0 p-0">
                                    @csrf
                                    <button type="submit" class="list-group-item list-group-item-action p-2.5 p-sm-3 text-start border-0 border-bottom {{ !$notif->is_read ? 'bg-light text-dark fw-bold' : 'text-muted' }}">
                                        <div class="d-flex align-items-start gap-2">
                                            <span class="fs-6 text-warning mt-0.5">
                                                <i class="fa-solid {{ $notif->type === 'new_order' ? 'fa-bag-shopping' : 'fa-bell' }}"></i>
                                            </span>
                                            <div class="w-100">
                                                <div class="fw-bold text-dark small mb-0 d-flex align-items-center justify-content-between notif-item-title">
                                                    <span>{{ $notif->title }}</span>
                                                    @if(!$notif->is_read)
                                                        <span class="badge bg-primary rounded-circle p-1" style="width: 6px; height: 6px;" title="Unread"></span>
                                                    @endif
                                                </div>
                                                <div class="text-secondary small text-truncate notif-item-msg" style="max-width: 240px; font-size: 0.78rem;">{{ $notif->message }}</div>
                                                <div class="text-muted extra-small mt-1 notif-item-time" style="font-size: 0.7rem;">{{ $notif->created_at->diffForHumans() }}</div>
                                            </div>
                                        </div>
                                    </button>
                                </form>
                            @empty
                                <div class="p-3 text-center text-muted small">No recent notifications</div>
                            @endforelse
                        </div>
                        <div class="p-2 text-center bg-light border-top rounded-bottom-4">
                            <a href="{{ route('admin.notifications.index') }}" class="small fw-bold text-decoration-none text-dark notif-footer-link">View All Notifications <i class="fa-solid fa-arrow-right ms-1"></i></a>
                        </div>
                    </div>
                </div>

                <div class="dropdown">
                    <button class="btn btn-light dropdown-toggle rounded-pill px-3" type="button" data-bs-toggle="dropdown">
                        <i class="fa-solid fa-user-shield me-1 text-warning"></i>
                        <span>Quara</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end border-0 shadow-sm">
                        <li>
                            <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#changePasswordModal">
                                <i class="fa-solid fa-key me-2 text-warning"></i> Change Password
                            </button>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <form action="{{ route('admin.logout') }}" method="POST">
                                @csrf
                                <button type="submit" class="dropdown-item text-danger">
                                    <i class="fa-solid fa-right-from-bracket me-2"></i> Logout
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>
        </header>

        <!-- Main Body -->
        <div class="p-2 p-md-3">
            @if(session('success'))
                <div class="alert alert-success alert-dismissible fade show rounded-3 shadow-sm" role="alert">
                    <i class="fa-solid fa-check-circle me-2"></i> {{ session('success') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            @endif

            @if(session('error'))
                <div class="alert alert-danger alert-dismissible fade show rounded-3 shadow-sm" role="alert">
                    <i class="fa-solid fa-exclamation-triangle me-2"></i> {{ session('error') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            @endif

            @yield('content')
        </div>
    </div>

    <!-- Change Password Modal -->
    <div class="modal fade" id="changePasswordModal" tabindex="-1" aria-labelledby="changePasswordModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-header bg-dark text-white rounded-top-4 py-3">
                    <h5 class="modal-title font-serif fw-bold" id="changePasswordModalLabel">
                        <i class="fa-solid fa-key text-warning me-2"></i> Change Admin Password
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="{{ route('admin.change-password') }}" method="POST">
                    @csrf
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label for="old_password" class="form-label fw-semibold text-dark">Old Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-lock text-muted"></i></span>
                                <input type="password" class="form-control border-start-0 border-end-0 @error('old_password') is-invalid @enderror" id="old_password" name="old_password" placeholder="Enter old password" required>
                                <span class="input-group-text bg-light border-start-0 role-button toggle-password-btn" data-target="old_password" style="cursor: pointer;">
                                    <i class="fa-solid fa-eye text-muted"></i>
                                </span>
                            </div>
                            @error('old_password')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label for="new_password" class="form-label fw-semibold text-dark">New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-key text-muted"></i></span>
                                <input type="password" class="form-control border-start-0 border-end-0 @error('new_password') is-invalid @enderror" id="new_password" name="new_password" placeholder="Enter new password (min 6 chars)" required minlength="6">
                                <span class="input-group-text bg-light border-start-0 role-button toggle-password-btn" data-target="new_password" style="cursor: pointer;">
                                    <i class="fa-solid fa-eye text-muted"></i>
                                </span>
                            </div>
                            @error('new_password')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label for="new_password_confirmation" class="form-label fw-semibold text-dark">Confirm New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0"><i class="fa-solid fa-circle-check text-muted"></i></span>
                                <input type="password" class="form-control border-start-0 border-end-0" id="new_password_confirmation" name="new_password_confirmation" placeholder="Confirm new password" required>
                                <span class="input-group-text bg-light border-start-0 role-button toggle-password-btn" data-target="new_password_confirmation" style="cursor: pointer;">
                                    <i class="fa-solid fa-eye text-muted"></i>
                                </span>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer bg-light rounded-bottom-4 border-0 px-4 py-3">
                        <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-warning rounded-pill px-4 fw-bold text-dark" style="background-color: var(--qw-gold); border-color: var(--qw-gold);">
                            <i class="fa-solid fa-shield-halved me-1"></i> Update Password
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const sidebarToggle = document.getElementById('sidebarToggle');
            const sidebarCloseBtn = document.getElementById('sidebarCloseBtn');
            const sidebarOverlay = document.getElementById('sidebarOverlay');
            const menuSearch = document.getElementById('adminMenuSearch');
            const menuList = menuSearch?.closest('nav')?.querySelector('ul');
            const noMenuResults = document.getElementById('adminMenuNoResults');

            menuSearch?.addEventListener('input', function() {
                if (!menuList) return;
                const query = this.value.trim().toLocaleLowerCase();
                const entries = Array.from(menuList.children);
                const items = entries.filter(entry => entry.classList.contains('nav-item'));
                items.forEach(item => {
                    const label = item.querySelector('.nav-link')?.textContent?.trim().toLocaleLowerCase() || '';
                    item.classList.toggle('d-none', query !== '' && !label.includes(query));
                });

                entries.forEach((entry, index) => {
                    if (!entry.classList.contains('nav-heading')) return;
                    if (query === '') {
                        entry.classList.remove('d-none');
                        return;
                    }
                    const followingItems = entries.slice(index + 1).filter(next => next.classList.contains('nav-item'));
                    const nextHeadingIndex = entries.findIndex((next, nextIndex) => nextIndex > index && next.classList.contains('nav-heading'));
                    const sectionItems = nextHeadingIndex === -1
                        ? followingItems
                        : followingItems.filter(item => entries.indexOf(item) < nextHeadingIndex);
                    entry.classList.toggle('d-none', !sectionItems.some(item => !item.classList.contains('d-none')));
                });

                const hasResults = items.some(item => !item.classList.contains('d-none'));
                noMenuResults?.classList.toggle('d-none', hasResults || query === '');
            });

            if (sidebarToggle) {
                sidebarToggle.addEventListener('click', function(e) {
                    window.toggleAdminSidebar(e);
                });
            }
            if (sidebarCloseBtn) {
                sidebarCloseBtn.addEventListener('click', window.closeAdminSidebar);
            }
            if (sidebarOverlay) {
                sidebarOverlay.addEventListener('click', window.closeAdminSidebar);
            }
        });

        function handleAdminFormSubmit(form) {
            const submitBtn = form.querySelector('button[type="submit"]');
            if (submitBtn && !submitBtn.disabled) {
                submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i> UPLOADING & SAVING... PLEASE WAIT...';
                setTimeout(function() {
                    submitBtn.disabled = true;
                }, 10);
            }
            return true;
        }

        document.querySelectorAll('.toggle-password-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var targetId = this.getAttribute('data-target');
                var input = document.getElementById(targetId);
                var icon = this.querySelector('i');
                if (input && icon) {
                    if (input.type === 'password') {
                        input.type = 'text';
                        icon.classList.remove('fa-eye');
                        icon.classList.add('fa-eye-slash');
                    } else {
                        input.type = 'password';
                        icon.classList.remove('fa-eye-slash');
                        icon.classList.add('fa-eye');
                    }
                }
            });
        });
        // Globally prevent mouse wheel scrolling & touchpad micro-pan from changing number input values project-wide
        document.addEventListener('wheel', function (e) {
            if (e.target && e.target.tagName === 'INPUT' && e.target.type === 'number') {
                e.preventDefault();
                e.target.blur();
            }
        }, { passive: false });

        document.addEventListener('keydown', function (e) {
            if (e.target && e.target.tagName === 'INPUT' && e.target.type === 'number') {
                if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
                    e.preventDefault();
                }
            }
        });
    </script>
    @if($errors->has('old_password') || $errors->has('new_password'))
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            var modalEl = document.getElementById('changePasswordModal');
            if (modalEl) {
                var modal = new bootstrap.Modal(modalEl);
                modal.show();
            }
        });
    </script>
    @endif
    <script src="{{ asset('js/pincode_autofill.js') }}?v={{ filemtime(public_path('js/pincode_autofill.js')) }}" data-directory-url="{{ asset('data/pincodes.json') }}" data-lookup-url="{{ route('address.pincode') }}"></script>
    @yield('scripts')
</body>
</html>
