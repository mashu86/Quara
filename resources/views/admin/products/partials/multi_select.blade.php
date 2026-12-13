@php
    // $name, $options (value => label), $allLabel, optional $selectedValues (defaults to the request's values)
    $selected = collect((array) ($selectedValues ?? request()->input($name, [])))->map(fn ($v) => (string) $v)->filter()->all();
    $selectedLabels = collect($options)->only($selected)->values();
    $buttonText = $selectedLabels->isEmpty() ? $allLabel
        : ($selectedLabels->count() === 1 ? $selectedLabels->first() : $selectedLabels->count() . ' selected');
@endphp
<div class="dropdown multi-select-filter w-100">
    <button class="form-select rounded-3 text-start text-truncate" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" data-all-label="{{ $allLabel }}">
        <span class="multi-select-text">{{ $buttonText }}</span>
    </button>
    <div class="dropdown-menu shadow-sm p-2 w-100" style="max-height: 300px; overflow-y: auto; min-width: 220px;">
        <label class="dropdown-item d-flex align-items-center gap-2 rounded-2 small fw-semibold">
            <input type="checkbox" class="form-check-input mt-0 multi-select-all" {{ empty($selected) ? 'checked' : '' }}>
            {{ $allLabel }}
        </label>
        <div class="dropdown-divider my-1"></div>
        @foreach($options as $value => $label)
            <label class="dropdown-item d-flex align-items-center gap-2 rounded-2 small" style="white-space: normal;">
                <input type="checkbox" class="form-check-input mt-0 multi-select-option" name="{{ $name }}[]" value="{{ $value }}" data-label="{{ $label }}" {{ in_array((string) $value, $selected, true) ? 'checked' : '' }}>
                {{ $label }}
            </label>
        @endforeach
    </div>
</div>
@once
    <script>
    document.addEventListener('change', (event) => {
        const box = event.target.closest('.multi-select-filter');
        if (!box || !event.target.matches('input[type="checkbox"]')) return;
        const options = [...box.querySelectorAll('.multi-select-option')];
        const all = box.querySelector('.multi-select-all');
        if (event.target === all) {
            options.forEach(option => { option.checked = false; });
            all.checked = true;
        } else {
            all.checked = !options.some(option => option.checked);
        }
        const checked = options.filter(option => option.checked);
        const text = box.querySelector('.multi-select-text');
        const button = box.querySelector('[data-all-label]');
        text.textContent = checked.length === 0 ? button.dataset.allLabel
            : (checked.length === 1 ? checked[0].dataset.label : checked.length + ' selected');
    });
    </script>
@endonce
