@php
    $dateFormat = App\Http\Requests\Admin\SavePromotionRequest::DATE_FORMAT;
    $values = [
        'code' => $promotion?->code,
        'type' => $promotion?->type,
        'value' => $promotion?->value,
        'starts_at' => $promotion?->starts_at?->format($dateFormat),
        'ends_at' => $promotion?->ends_at?->format($dateFormat),
        'max_uses' => $promotion?->max_uses,
    ];

    // After a rejected submission show what was written, also when a field was cleared.
    if (session()->hasOldInput()) {
        $values = array_map(fn (string $field) => is_string(old($field)) ? old($field) : '', array_combine(array_keys($values), array_keys($values)));
    }
@endphp

<div class="mb-3">
    <label class="form-label" for="code">Código</label>
    <input
        class="form-control @error('code') is-invalid @enderror"
        id="code"
        name="code"
        type="text"
        value="{{ $values['code'] }}"
        maxlength="50"
        autocomplete="off"
        autocapitalize="characters"
        spellcheck="false"
        required
        autofocus
        aria-describedby="code-help @error('code') code-error @enderror"
    >
    <div class="form-text" id="code-help">Letras sin tilde, números, guiones y guiones bajos. Se guarda en mayúsculas.</div>
    @error('code')
        <div class="invalid-feedback" id="code-error">{{ $message }}</div>
    @enderror
</div>

<div class="row">
    <div class="col-md-6 mb-3">
        <label class="form-label" for="type">Tipo de descuento</label>
        <select
            class="form-select @error('type') is-invalid @enderror"
            id="type"
            name="type"
            required
            aria-describedby="@error('type') type-error @enderror"
        >
            <option value="">Selecciona un tipo</option>
            <option value="percentage" @selected($values['type'] === 'percentage')>Porcentaje</option>
            <option value="fixed" @selected($values['type'] === 'fixed')>Valor fijo</option>
        </select>
        @error('type')
            <div class="invalid-feedback" id="type-error">{{ $message }}</div>
        @enderror
    </div>

    <div class="col-md-6 mb-3">
        <label class="form-label" for="value">Valor</label>
        <input
            class="form-control @error('value') is-invalid @enderror"
            id="value"
            name="value"
            type="number"
            value="{{ $values['value'] }}"
            min="0.01"
            step="0.01"
            inputmode="decimal"
            required
            aria-describedby="value-help @error('value') value-error @enderror"
        >
        <div class="form-text" id="value-help">Porcentaje: entre 0.01 y 99.99. Valor fijo: monto en dólares mayor que cero.</div>
        @error('value')
            <div class="invalid-feedback" id="value-error">{{ $message }}</div>
        @enderror
    </div>

    <div class="col-md-6 mb-3">
        <label class="form-label" for="starts_at">Válido desde <span class="text-body-secondary">(opcional)</span></label>
        <input
            class="form-control @error('starts_at') is-invalid @enderror"
            id="starts_at"
            name="starts_at"
            type="datetime-local"
            value="{{ $values['starts_at'] }}"
            aria-describedby="@error('starts_at') starts-at-error @enderror"
        >
        @error('starts_at')
            <div class="invalid-feedback" id="starts-at-error">{{ $message }}</div>
        @enderror
    </div>

    <div class="col-md-6 mb-3">
        <label class="form-label" for="ends_at">Válido hasta <span class="text-body-secondary">(opcional)</span></label>
        <input
            class="form-control @error('ends_at') is-invalid @enderror"
            id="ends_at"
            name="ends_at"
            type="datetime-local"
            value="{{ $values['ends_at'] }}"
            aria-describedby="@error('ends_at') ends-at-error @enderror"
        >
        @error('ends_at')
            <div class="invalid-feedback" id="ends-at-error">{{ $message }}</div>
        @enderror
    </div>
</div>

<div class="mb-4">
    <label class="form-label" for="max_uses">Máximo de usos <span class="text-body-secondary">(opcional)</span></label>
    <input
        class="form-control @error('max_uses') is-invalid @enderror"
        id="max_uses"
        name="max_uses"
        type="number"
        value="{{ $values['max_uses'] }}"
        min="1"
        step="1"
        inputmode="numeric"
        aria-describedby="max-uses-help @error('max_uses') max-uses-error @enderror"
    >
    <div class="form-text" id="max-uses-help">Déjalo vacío para no limitar los usos.</div>
    @error('max_uses')
        <div class="invalid-feedback" id="max-uses-error">{{ $message }}</div>
    @enderror
</div>
