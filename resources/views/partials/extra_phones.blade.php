{{-- Extra phone numbers: "Add New" adds one more number input. Pass $extraPhones (comma string or array). --}}
@php
    $extraList = old('extra_phones', is_array($extraPhones ?? null) ? $extraPhones : array_filter(explode(',', (string) ($extraPhones ?? ''))));
@endphp
<div class="extra-phones-box" data-extra-phones>
    <div data-extra-phones-list>
        @foreach($extraList as $phone)
            <div class="input-group mt-2" data-extra-phone-row>
                <input type="tel" name="extra_phones[]" class="form-control rounded-start-3" placeholder="Another mobile number" value="{{ $phone }}" maxlength="20">
                <button type="button" class="btn btn-outline-danger" data-extra-phone-remove title="Remove"><i class="fa-solid fa-xmark"></i></button>
            </div>
        @endforeach
    </div>
    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill mt-2" data-extra-phone-add>
        <i class="fa-solid fa-plus me-1"></i> Add New Number
    </button>
</div>
@once
<script>
window.QuaraExtraPhones = {
    rowHtml: v => `<div class="input-group mt-2" data-extra-phone-row>
        <input type="tel" name="extra_phones[]" class="form-control rounded-start-3" placeholder="Another mobile number" maxlength="20">
        <button type="button" class="btn btn-outline-danger" data-extra-phone-remove title="Remove"><i class="fa-solid fa-xmark"></i></button></div>`,
    add(box, value = '') {
        const list = box.querySelector('[data-extra-phones-list]');
        list.insertAdjacentHTML('beforeend', this.rowHtml());
        const input = list.lastElementChild.querySelector('input');
        input.value = value;
        return input;
    },
    /** Replaces all extra numbers in the box (used by image auto-fill). */
    set(box, values) {
        box.querySelector('[data-extra-phones-list]').innerHTML = '';
        (values || []).forEach(v => this.add(box, v));
    },
};
document.addEventListener('click', e => {
    const add = e.target.closest('[data-extra-phone-add]');
    if (add) { QuaraExtraPhones.add(add.closest('[data-extra-phones]')).focus(); return; }
    const remove = e.target.closest('[data-extra-phone-remove]');
    if (remove) remove.closest('[data-extra-phone-row]').remove();
});
</script>
@endonce
