{{-- The ul/li structure carries the skin's searchFormLine layout. --}}
@props(['config' => [], 'subject' => null, 'partId' => null])
<x-classic.parts :id="$partId" name="searchFormLine">
    <div class="sortHandle">
        <form method="GET" action="{{ route('search.dispatch') }}">
            <ul>
                <li><img src="{{ asset('images/icon_search.gif') }}" alt=""></li>
                <li>
                    @unless (\App\Support\Feature::Group->enabled())
                        <input type="hidden" name="search_module" value="member">
                    @endunless
                    <input type="text" class="input_text" name="search_query" size="30" value="" aria-label="{{ __('Search') }}">
                </li>
                @if (\App\Support\Feature::Group->enabled())
                    <li>
                        <select name="search_module" aria-label="{{ __('Search target') }}">
                            <option value="member">{{ __('Member') }}</option>
                            <option value="community">{{ __('%Community%') }}</option>
                        </select>
                    </li>
                @endif
                <li><input type="submit" class="input_submit" value="{{ __('Search') }}"></li>
            </ul>
        </form>
    </div>
</x-classic.parts>
