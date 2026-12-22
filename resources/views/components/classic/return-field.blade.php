{{-- Names the page the form is on for SameOriginReferer::namedOr(). A page drawn in reply to a POST has no URL to go back to. --}}
@if (request()->isMethod('GET'))
<input type="hidden" name="return" value="{{ url()->full() }}">
@endif
