@extends('layouts.admin')

@section('title', 'Category Master - ' . $siteName . ' Admin')

@section('content')
<style>
    .cat-sticky-col {
        position: sticky;
        left: 0;
        z-index: 5;
        background-color: #ffffff !important;
        box-shadow: 2px 0 6px rgba(0, 0, 0, 0.06);
    }
    thead th.cat-sticky-col {
        z-index: 6;
        background-color: #f8f9fa !important;
    }
    .cat-img-wrapper {
        position: relative;
        width: 44px;
        height: 44px;
        border-radius: 8px;
        overflow: hidden;
        cursor: pointer;
        display: inline-block;
        flex-shrink: 0;
    }
    .cat-img-overlay {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0, 0, 0, 0.35);
        display: flex;
        align-items: center;
        justify-content: center;
        opacity: 0.85;
        transition: opacity 0.2s ease;
    }
    .cat-img-wrapper:hover .cat-img-overlay {
        opacity: 1;
        background: rgba(0, 0, 0, 0.52);
    }
    .cat-action-btn {
        width: 28px;
        height: 28px;
        font-size: 0.7rem;
    }
    @media (min-width: 576px) {
        .cat-action-btn {
            width: 32px;
            height: 32px;
            font-size: 0.8rem;
        }
    }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 mb-md-4 gap-2">
    <div>
        <h4 class="fw-bold mb-0" style="font-size: 0.95rem;">Category Master</h4>
        <p class="text-muted small mb-0 d-none d-sm-block">Organize and manage apparel categories</p>
    </div>
    <a href="{{ route('admin.categories.create') }}" class="btn btn-warning rounded-3 fw-bold btn-sm px-2.5 px-sm-3 py-1 text-nowrap" style="font-size: 0.78rem; background-color: var(--qw-gold); border-color: var(--qw-gold);" title="Add New Category">
        <i class="fa-solid fa-plus me-0 me-sm-1"></i><span class="d-none d-sm-inline"> Add Category</span>
    </a>
</div>

<!-- Search & Filters -->
<div class="card border-0 rounded-4 shadow-sm mb-4">
    <div class="card-body">
        <form action="{{ route('admin.categories.index') }}" method="GET" class="row g-3">
            <div class="col-md-5">
                <input type="text" name="search" class="form-control rounded-3" placeholder="Search category name..." value="{{ request()->search }}">
            </div>
            <div class="col-md-3">
                <select name="status" class="form-select rounded-3">
                    <option value="">All Statuses</option>
                    <option value="active" {{ request()->status === 'active' ? 'selected' : '' }}>Active</option>
                    <option value="inactive" {{ request()->status === 'inactive' ? 'selected' : '' }}>Inactive</option>
                </select>
            </div>
            <div class="col-md-2">
                <select name="sort" class="form-select rounded-3">
                    <option value="newest" {{ request()->sort === 'newest' ? 'selected' : '' }}>Newest</option>
                    <option value="oldest" {{ request()->sort === 'oldest' ? 'selected' : '' }}>Oldest</option>
                    <option value="name" {{ request()->sort === 'name' ? 'selected' : '' }}>Name A-Z</option>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-dark w-100 rounded-3">Filter</button>
            </div>
        </form>
    </div>
</div>

<!-- Table -->
<div class="card border-0 rounded-4 shadow-sm" id="category-list" data-next-url="{{ $categories->nextPageUrl() }}">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="cat-sticky-col text-center" style="min-width: 105px;">Image / Category</th>
                        <th>Text Color</th>
                        <th>Products Count</th>
                        <th>Offer Sale Category?</th>
                        <th>Status Toggle</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody id="category-table-body">
                    @forelse($categories as $category)
                        <tr>
                            <td class="cat-sticky-col text-center py-2.5 px-2">
                                <div class="d-flex flex-column align-items-center justify-content-center">
                                    @php
                                        $hasBg = !empty($category->background_image);
                                        $imgSrc = $hasBg ? $category->background_image_url : '';
                                        $isOffer = $category->is_offer_category || $category->is_combo_offer;
                                    @endphp
                                    <div class="cat-img-wrapper border shadow-xs mb-1" onclick="openCategoryPreview('{{ addslashes($imgSrc) }}', '{{ addslashes($category->name) }}')" title="Click to preview category image">
                                        @if($hasBg)
                                            <img src="{{ $imgSrc }}" alt="{{ $category->name }}" class="w-100 h-100" style="object-fit: cover;">
                                        @else
                                            <div class="w-100 h-100 bg-dark d-flex align-items-center justify-content-center text-white-50" style="font-size: 0.65rem;">
                                                Default
                                            </div>
                                        @endif
                                        <div class="cat-img-overlay">
                                            <i class="fa-solid fa-eye text-white" style="font-size: 0.72rem;"></i>
                                        </div>
                                    </div>
                                    <div class="fw-bold text-dark lh-sm text-truncate d-flex align-items-center gap-1" style="font-size: 0.78rem; max-width: 110px;" title="{{ $category->name }}">
                                        @if($isOffer)
                                            <span title="Offer Sale Category" style="color: #d4af37;">{{ ($category->offer_type ?? 'combo') === 'combo' ? '👑' : '🏷️' }}</span>
                                        @endif
                                        <span>{{ $category->name }}</span>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="badge rounded-pill border px-2.5 py-1" style="background-color: #f8f8f8; color: {{ $category->text_color }}; font-size: 0.75rem;">
                                    <i class="fa-solid fa-circle me-1" style="color: {{ $category->text_color }};"></i> {{ $category->text_color }}
                                </span>
                            </td>
                            <td>
                                <span class="badge bg-secondary rounded-pill px-3 py-1 fw-bold" style="font-size: 0.78rem;">{{ $category->products_count }}</span>
                            </td>
                            <td>
                                @if($isOffer)
                                    @if(($category->offer_type ?? 'combo') === 'combo')
                                        <span class="badge bg-warning text-dark border border-warning rounded-pill px-2.5 py-1 fw-bold" style="font-size: 0.74rem; background-color: #fff3cd !important;">
                                            <i class="fa-solid fa-crown text-warning me-1"></i> YES (👑 Combo Offer)
                                        </span>
                                        <div class="small text-muted mt-1" style="font-size: 0.7rem;">
                                            Min: <strong>{{ $category->min_count }} Pcs</strong> | ₹<strong>{{ number_format($category->combo_price, 2) }}</strong><br>
                                            Del: <strong>{{ $category->delivery_charge == 0 ? 'FREE' : '₹'.number_format($category->delivery_charge, 2) }}</strong>
                                        </div>
                                    @else
                                        <span class="badge bg-warning text-dark border border-warning rounded-pill px-2.5 py-1 fw-bold" style="font-size: 0.74rem; background-color: #fff3cd !important;">
                                            <i class="fa-solid fa-tags text-warning me-1"></i> YES (🏷️ Product Discount)
                                        </span>
                                        <div class="small text-muted mt-1" style="font-size: 0.7rem;">
                                            Discount: <strong>{{ $category->discount_type === 'percentage' ? $category->discount_value . '%' : '₹' . number_format($category->discount_value, 2) }}</strong>
                                        </div>
                                    @endif
                                @else
                                    <span class="badge bg-light text-secondary border rounded-pill px-2.5 py-1" style="font-size: 0.74rem;">
                                        NO
                                    </span>
                                @endif
                            </td>
                            <td>
                                @if($isOffer)
                                    <div class="form-check form-switch mb-0 d-inline-block">
                                        <input class="form-check-input category-status-switch" type="checkbox" role="switch"
                                               data-category-id="{{ $category->id }}"
                                               data-offer="1"
                                               data-url="{{ route('admin.categories.toggle-status', $category->id) }}"
                                               data-preview-url="{{ route('admin.categories.deactivation-preview', $category->id) }}"
                                               id="switch_cat_{{ $category->id }}"
                                               {{ $category->is_active_offer ? 'checked' : '' }}
                                               style="cursor: pointer; width: 2.5em; height: 1.25em;">
                                        <label class="form-check-label small fw-bold ms-1" id="label_cat_{{ $category->id }}" for="switch_cat_{{ $category->id }}" style="font-size: 0.75rem;">
                                            {{ $category->is_active_offer ? 'Active' : 'Inactive' }}
                                        </label>
                                    </div>
                                    <div class="small text-muted" style="font-size: 0.68rem;"><i class="fa-solid fa-crown text-warning me-1"></i>Offer</div>
                                    <div class="small text-muted" id="cv_label_cat_{{ $category->id }}" style="font-size: 0.68rem;">{{ $category->inactiveClientVisibilityLabel() }}</div>
                                @else
                                    <div class="form-check form-switch mb-0 d-inline-block">
                                        <input class="form-check-input category-status-switch" type="checkbox" role="switch"
                                               data-category-id="{{ $category->id }}"
                                               data-url="{{ route('admin.categories.toggle-status', $category->id) }}"
                                               data-preview-url="{{ route('admin.categories.deactivation-preview', $category->id) }}"
                                               id="switch_cat_{{ $category->id }}"
                                               {{ $category->status === 'active' ? 'checked' : '' }}
                                               style="cursor: pointer; width: 2.5em; height: 1.25em;">
                                        <label class="form-check-label small fw-bold ms-1" id="label_cat_{{ $category->id }}" for="switch_cat_{{ $category->id }}" style="font-size: 0.75rem;">
                                            {{ ucfirst($category->status) }}
                                        </label>
                                    </div>
                                    <div class="small text-muted" id="cv_label_cat_{{ $category->id }}" style="font-size: 0.68rem;">{{ $category->inactiveClientVisibilityLabel() }}</div>
                                @endif
                            </td>
                            <td class="text-end pe-2 pe-sm-3">
                                <div class="d-flex align-items-center justify-content-end gap-2 gap-sm-2.5 flex-nowrap">
                                    <a href="{{ route('admin.categories.edit', $category->id) }}" class="btn btn-sm btn-outline-dark rounded-circle p-0 d-inline-flex align-items-center justify-content-center shadow-sm cat-action-btn" title="Edit Category">
                                        <i class="fa-solid fa-pen-to-square"></i>
                                    </a>

                                    <a href="{{ route('admin.categories.products', $category) }}" class="btn btn-sm btn-outline-primary rounded-circle p-0 d-inline-flex align-items-center justify-content-center shadow-sm cat-action-btn" title="Manage category products" aria-label="Manage products in {{ $category->name }}">
                                        <i class="fa-solid fa-door-open"></i>
                                    </a>

                                    @if(!$isOffer)
                                        <form action="{{ route('admin.categories.destroy', $category->id) }}" method="POST" class="d-inline mb-0" onsubmit="return confirm('Are you sure you want to delete this category?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle p-0 d-inline-flex align-items-center justify-content-center shadow-sm cat-action-btn" title="Delete Category" {{ $category->products_count > 0 ? 'disabled' : '' }}>
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">No categories found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer bg-white py-3 text-center small text-muted" id="category-load-sentinel" aria-live="polite">
        {{ $categories->hasMorePages() ? 'Scroll down to load more categories…' : 'All categories loaded.' }}
    </div>
</div>

<!-- Category Deactivate Modal: shows the category's products and asks what customers keep seeing -->
<div class="modal fade" id="categoryDeactivateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-dark text-white py-2.5 px-3">
                <h5 class="modal-title fs-6 fw-bold text-truncate">Deactivate <span id="deactivateCategoryName"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <p class="small text-muted mb-2"><span id="deactivateIntro"></span> <span class="fw-bold" id="deactivateProductCount"></span></p>
                <div id="deactivateProductList" class="border rounded-3 px-2 mb-3" style="max-height: 40vh; overflow-y: auto;"></div>
                <div class="fw-bold small mb-2">What should customers see of these products?</div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="radio" name="client_visibility" id="cv_hide_all" value="hide_all">
                    <label class="form-check-label small" for="cv_hide_all"><strong>Do not display any product</strong><br><span class="text-muted">Products stay active but are not listed on the website.</span></label>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="radio" name="client_visibility" id="cv_available_only" value="available_only">
                    <label class="form-check-label small" for="cv_available_only"><strong>Display only available products</strong><br><span class="text-muted">Sold out, booked and inactive products are hidden.</span></label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="client_visibility" id="cv_show_all" value="show_all" checked>
                    <label class="form-check-label small" for="cv_show_all"><strong>Display all products</strong> (default)<br><span class="text-muted">All products stay listed as they are now, just without this category.</span></label>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-light rounded-pill" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-danger rounded-pill" id="confirmDeactivateBtn">Deactivate category</button>
            </div>
        </div>
    </div>
</div>

<!-- Category Image Preview Modal -->
<div class="modal fade" id="categoryPreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-dark text-white py-2.5 px-3">
                <h5 class="modal-title fs-6 fw-bold text-truncate" id="categoryPreviewTitle">Category Image Preview</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3 text-center bg-light">
                <div id="categoryPreviewContent">
                    <img id="categoryPreviewImg" src="" alt="Category Image" class="img-fluid rounded-3 border shadow-sm" style="max-height: 75vh; object-fit: contain;">
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    const csrfToken = '{{ csrf_token() }}';
    const deactivateModalEl = document.getElementById('categoryDeactivateModal');
    let pendingDeactivation = null;

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
    const availabilityBadge = {
        available: '<span class="badge bg-success-subtle text-success border border-success-subtle">Available</span>',
        sold: '<span class="badge bg-secondary-subtle text-secondary border">Sold out</span>',
        booked: '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Booked</span>',
        inactive: '<span class="badge bg-light text-muted border">Inactive</span>',
    };

    function sendCategoryToggle(switchEl, clientVisibility) {
        const labelEl = document.getElementById('label_cat_' + switchEl.dataset.categoryId);
        const isChecked = switchEl.checked;
        switchEl.disabled = true;

        return fetch(switchEl.dataset.url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(clientVisibility ? { client_visibility: clientVisibility } : {})
        })
        .then(response => response.json())
        .then(data => {
            switchEl.disabled = false;
            if (data.success) {
                if (labelEl) labelEl.textContent = data.status.charAt(0).toUpperCase() + data.status.slice(1);
                const cvLabelEl = document.getElementById('cv_label_cat_' + switchEl.dataset.categoryId);
                if (cvLabelEl) cvLabelEl.textContent = data.client_visibility_label || '';
            } else {
                switchEl.checked = !isChecked;
                alert(data.message || 'Failed to update category status.');
            }
        })
        .catch(() => {
            switchEl.disabled = false;
            switchEl.checked = !isChecked;
            alert('An error occurred while updating category status.');
        });
    }

    async function openDeactivateModal(switchEl) {
        pendingDeactivation = switchEl;
        const modal = bootstrap.Modal.getOrCreateInstance(deactivateModalEl);
        const listEl = document.getElementById('deactivateProductList');
        document.getElementById('deactivateCategoryName').textContent = '';
        document.getElementById('deactivateIntro').textContent = switchEl.dataset.offer === '1'
            ? 'The offer will be hidden from customers. Its products stay in the offer and come back when it is switched on again.'
            : 'The category will be hidden from customers and these products will be removed from it.';
        document.getElementById('deactivateProductCount').textContent = '';
        document.querySelector('#categoryDeactivateModal input[value="show_all"]').checked = true;
        listEl.innerHTML = '<div class="text-center text-muted small py-4">Loading products…</div>';
        modal.show();

        try {
            const response = await fetch(switchEl.dataset.previewUrl, { headers: { 'Accept': 'application/json' } });
            if (!response.ok) throw new Error();
            const data = await response.json();
            document.getElementById('deactivateCategoryName').textContent = data.category;
            document.getElementById('deactivateProductCount').textContent =
                `${data.counts.total} product(s), ${data.counts.available} available`;
            listEl.innerHTML = data.products.length
                ? data.products.map(p => `
                    <div class="d-flex align-items-center gap-2 py-2 border-bottom">
                        <img src="${escapeHtml(p.image)}" alt="" class="rounded border" style="width:40px;height:40px;object-fit:cover;">
                        <div class="flex-grow-1 small text-truncate">
                            <div class="fw-bold">${escapeHtml(p.product_code)}</div>
                            <div class="text-muted text-truncate">${escapeHtml(p.name)}</div>
                        </div>
                        ${availabilityBadge[p.availability] || ''}
                    </div>`).join('')
                : '<div class="text-center text-muted small py-4">No products in this category.</div>';
        } catch (error) {
            listEl.innerHTML = '<div class="text-center text-danger small py-4">Could not load products.</div>';
        }
    }

    // Delegated so rows added by infinite scroll work too.
    document.addEventListener('change', function (event) {
        const switchEl = event.target.closest('.category-status-switch');
        if (!switchEl) return;
        if (switchEl.checked) {
            sendCategoryToggle(switchEl, null);
        } else {
            // Ask what customers should see before the category goes inactive.
            switchEl.checked = true;
            openDeactivateModal(switchEl);
        }
    });

    document.getElementById('confirmDeactivateBtn')?.addEventListener('click', function () {
        if (!pendingDeactivation) return;
        const switchEl = pendingDeactivation;
        pendingDeactivation = null;
        const mode = document.querySelector('#categoryDeactivateModal input[name="client_visibility"]:checked')?.value || 'show_all';
        bootstrap.Modal.getOrCreateInstance(deactivateModalEl).hide();
        switchEl.checked = false;
        sendCategoryToggle(switchEl, mode);
    });

    deactivateModalEl?.addEventListener('hidden.bs.modal', () => { pendingDeactivation = null; });

    const categoryList = document.getElementById('category-list');
    const loadSentinel = document.getElementById('category-load-sentinel');
    let loadingCategories = false;
    const loadMoreCategories = async () => {
        if (!categoryList?.dataset.nextUrl || loadingCategories) return;
        loadingCategories = true;
        loadSentinel.textContent = 'Loading more categories…';
        try {
            const url = new URL(categoryList.dataset.nextUrl, window.location.origin);
            url.searchParams.set('ajax', '1');
            const response = await fetch(url, { headers: { 'Accept': 'application/json' } });
            if (!response.ok) throw new Error('Could not load categories.');
            const data = await response.json();
            const parsed = new DOMParser().parseFromString(data.html, 'text/html');
            const nextRows = parsed.querySelectorAll('#category-table-body > tr');
            document.querySelector('#category-table-body').append(...nextRows);
            categoryList.dataset.nextUrl = data.next_page_url || '';
            loadSentinel.textContent = data.has_more ? 'Scroll down to load more categories…' : 'All categories loaded.';
        } catch (error) {
            loadSentinel.textContent = error.message || 'Could not load categories.';
        } finally {
            loadingCategories = false;
        }
    };

    if (loadSentinel && 'IntersectionObserver' in window) {
        const categoryObserver = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting)) loadMoreCategories();
        }, { rootMargin: '250px' });
        categoryObserver.observe(loadSentinel);
    } else if (loadSentinel) {
        window.addEventListener('scroll', () => {
            if (loadSentinel.getBoundingClientRect().top < window.innerHeight + 250) loadMoreCategories();
        });
    }

    function openCategoryPreview(imageUrl, title) {
        const modalEl = document.getElementById('categoryPreviewModal');
        const titleEl = document.getElementById('categoryPreviewTitle');
        const contentEl = document.getElementById('categoryPreviewContent');

        titleEl.textContent = title || 'Category Background Preview';

        if (imageUrl) {
            contentEl.innerHTML = `<img src="${imageUrl}" alt="${title}" class="img-fluid rounded-3 border shadow-sm" style="max-height: 75vh; object-fit: contain;">`;
        } else {
            contentEl.innerHTML = `
                <div class="p-4 bg-dark text-white rounded-3 border shadow-sm my-3 d-inline-block" style="min-width: 220px;">
                    <i class="fa-solid fa-image fa-3x text-secondary mb-2 opacity-50"></i>
                    <p class="mb-0 fw-bold small">Default Black Background Active</p>
                    <span class="small text-white-50" style="font-size: 0.72rem;">No custom background image uploaded</span>
                </div>`;
        }

        const modal = new bootstrap.Modal(modalEl);
        modal.show();
    }
</script>
@endsection
