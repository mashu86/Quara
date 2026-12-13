@extends('layouts.admin')

@section('title', 'Available Products - ' . $siteName . ' Admin')

@section('styles')
<style>
    .ap-stat .ap-label { font-size: .8rem; color: #6c757d; }
    .ap-stat .ap-value { font-size: 1.6rem; font-weight: 700; line-height: 1.2; word-break: break-word; }
    .ap-card .ap-name { font-weight: 700; font-size: 1rem; }
    .ap-card .ap-mini { font-size: .72rem; color: #6c757d; text-transform: uppercase; letter-spacing: .03em; }
    .ap-card .ap-num { font-weight: 700; font-size: 1.15rem; }
    .ap-offer { background: #f8f9fa; border-top: 1px dashed #dee2e6; }
    .ap-offer .form-control { font-size: .9rem; }
    @media (max-width: 575.98px) {
        .ap-stat .ap-value { font-size: 1.25rem; }
        .ap-card .ap-num { font-size: 1rem; }
    }
</style>
@endsection

@section('content')
<div class="mb-3">
    <h4 class="fw-bold mb-1"><i class="fa-solid fa-store text-success me-2"></i>Available Products</h4>
    <p class="text-muted mb-0 small">Active, unsold products on the website (reserved and booked pieces excluded).</p>
</div>

<div class="row g-2 g-md-3 mb-3">
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm ap-stat h-100"><div class="card-body p-3">
            <div class="ap-label">Available Products</div>
            <div class="ap-value text-success">{{ number_format($totalProducts) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm ap-stat h-100"><div class="card-body p-3">
            <div class="ap-label">Available Pieces</div>
            <div class="ap-value">{{ number_format($totalUnits) }}</div>
        </div></div>
    </div>
    <div class="col-12 col-md-4">
        <div class="card border-0 shadow-sm ap-stat h-100"><div class="card-body p-3">
            <div class="ap-label">Total Stock Value</div>
            <div class="ap-value text-primary">₹{{ number_format($totalValue, 2) }}</div>
        </div></div>
    </div>
</div>

<div class="row g-2 g-md-3">
    @forelse($cards as $card)
        <div class="col-12 col-sm-6 col-xl-4">
            <div class="card border-0 shadow-sm ap-card h-100" data-units="{{ $card['units'] }}" data-value="{{ $card['value'] }}">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <div class="ap-name">{{ $card['name'] }}</div>
                        @if($card['id'])
                            <a href="{{ route('admin.products.index', ['category_id' => $card['id'], 'stock_status' => 'in_stock', 'status' => 'active']) }}" class="btn btn-sm btn-outline-secondary py-0" title="View products"><i class="fa-solid fa-eye"></i></a>
                        @endif
                    </div>
                    <div class="row g-2 text-center">
                        <div class="col-4"><div class="ap-mini">Products</div><div class="ap-num text-success">{{ number_format($card['products']) }}</div></div>
                        <div class="col-4"><div class="ap-mini">Pieces</div><div class="ap-num">{{ number_format($card['units']) }}</div></div>
                        <div class="col-4"><div class="ap-mini">Value</div><div class="ap-num text-primary">₹{{ number_format($card['value']) }}</div></div>
                    </div>
                </div>
                <div class="ap-offer p-3">
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted">Normal total price</span>
                        <span class="fw-bold">₹{{ number_format($card['value'], 2) }}</span>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="ap-mini d-block mb-1">Offer count</label>
                            <input type="number" min="1" class="form-control form-control-sm js-offer-count" placeholder="e.g. 3" value="{{ $card['offer_count'] }}">
                        </div>
                        <div class="col-6">
                            <label class="ap-mini d-block mb-1">Base amount (₹)</label>
                            <input type="number" min="0" step="0.01" class="form-control form-control-sm js-offer-amount" placeholder="e.g. 999" value="{{ $card['offer_amount'] }}">
                        </div>
                    </div>
                    <div class="js-offer-result small text-muted">Enter offer count and base amount to see the offer total.</div>
                </div>
            </div>
        </div>
    @empty
        <div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body text-center text-muted py-4">No available products.</div></div></div>
    @endforelse
</div>
<p class="text-muted small mt-2">A product listed in more than one category is counted in each of them. Value uses the product's final (selling) price × available pieces.</p>
@endsection

@section('scripts')
<script>
(function () {
    const fmt = n => '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });

    function update(card) {
        const units = parseInt(card.dataset.units, 10) || 0;
        const value = parseFloat(card.dataset.value) || 0;
        const count = parseInt(card.querySelector('.js-offer-count').value, 10);
        const amount = parseFloat(card.querySelector('.js-offer-amount').value);
        const out = card.querySelector('.js-offer-result');

        if (!(count > 0) || !(amount >= 0) || isNaN(amount)) {
            out.className = 'js-offer-result small text-muted';
            out.textContent = 'Enter offer count and base amount to see the offer total.';
            return;
        }

        const sets = Math.floor(units / count);
        const leftover = units % count;
        const avgPrice = units ? value / units : 0;
        const offerTotal = sets * amount;
        const leftoverValue = leftover * avgPrice;
        const grand = offerTotal + leftoverValue;
        const diff = grand - value;

        out.className = 'js-offer-result small';
        out.innerHTML =
            '<div class="d-flex justify-content-between"><span class="text-muted">' + sets + ' sets × ' + fmt(amount) + '</span><span class="fw-semibold">' + fmt(offerTotal) + '</span></div>' +
            (leftover ? '<div class="d-flex justify-content-between"><span class="text-muted">' + leftover + ' leftover pcs (normal price)</span><span>' + fmt(leftoverValue) + '</span></div>' : '') +
            '<div class="d-flex justify-content-between border-top mt-1 pt-1"><span class="fw-bold">Offer total</span><span class="fw-bold text-success">' + fmt(grand) + '</span></div>' +
            '<div class="d-flex justify-content-between"><span class="text-muted">Difference vs normal</span><span class="fw-semibold ' + (diff < 0 ? 'text-danger' : 'text-success') + '">' + (diff < 0 ? '−' : '+') + fmt(Math.abs(diff)) + '</span></div>';
    }

    document.querySelectorAll('.ap-card').forEach(card => {
        card.querySelectorAll('input').forEach(i => i.addEventListener('input', () => update(card)));
        update(card);
    });
})();
</script>
@endsection
