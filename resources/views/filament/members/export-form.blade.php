@props(['ids' => null])
{{-- A native form, not Livewire: the response is the file itself. --}}
<form method="post" action="{{ route('admin.members.export') }}" class="op-members-export"
      x-on:submit="setTimeout(() => close(), 0)">
    @csrf
    @if ($ids !== null)
        <input type="hidden" name="scope" value="selected">
        <input type="hidden" name="ids" value="{{ $ids }}">
    @else
        <fieldset class="op-members-export__scope">
            <legend class="op-members-export__legend">{{ __('Members to export') }}</legend>
            <label class="op-members-export__choice">
                <x-filament::input.radio name="scope" value="all" checked />
                {{ __('All members') }}
            </label>
            <label class="op-members-export__choice">
                <x-filament::input.radio name="scope" value="range" />
                {{ __('Members by ID range') }}
            </label>
            <div class="op-members-export__range">
                @foreach (['from' => __('From ID'), 'to' => __('To ID')] as $name => $label)
                    <label class="op-members-export__field">
                        {{ $label }}
                        <x-filament::input.wrapper>
                            <x-filament::input type="number" :name="$name" min="1" step="1" inputmode="numeric"
                                x-on:input="$el.form.querySelector('[name=scope][value=range]').checked = true" />
                        </x-filament::input.wrapper>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
    <div>
        <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray">{{ __('Download CSV') }}</x-filament::button>
    </div>
</form>

@once
    <style>
        .op-members-export { display: grid; row-gap: 1rem; }
        .op-members-export__scope { display: grid; row-gap: 0.75rem; border: 0; margin: 0; padding: 0; min-width: 0; }
        .op-members-export__legend { font-size: 0.875rem; font-weight: 500; margin-bottom: 0.25rem; }
        .op-members-export__choice { display: flex; align-items: center; column-gap: 0.75rem; font-size: 0.875rem; }
        .op-members-export__range { display: grid; grid-template-columns: 1fr 1fr; column-gap: 0.75rem; padding-inline-start: 1.75rem; }
        .op-members-export__field { display: grid; row-gap: 0.25rem; font-size: 0.875rem; }
    </style>
@endonce
