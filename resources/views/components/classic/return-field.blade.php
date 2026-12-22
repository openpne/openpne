{{-- Names the page the form is on for SameOriginReferer::namedOr(). A page drawn in reply to a POST has no URL to go back to. --}}
@if (request()->isMethod('GET'))
{{-- current(), not full(): only it takes the scheme and host SameOriginReferer compares with. --}}
<input type="hidden" name="return" value="{{ url()->current().(($query = request()->getQueryString()) === null ? '' : '?'.$query) }}">
@endif
