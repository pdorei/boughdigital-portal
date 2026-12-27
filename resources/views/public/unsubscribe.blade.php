@extends('public.layout')
@section('title', 'Unsubscribe')
@section('content')
@if ($done === null)
<h1>Unsubscribe</h1>
<p>You will not receive any more emails from us.</p>
<form method="post" action="{{ route('unsubscribe.confirm') }}"><input type="hidden" name="token" value="{{ $token }}"><button class="btn" type="submit">Unsubscribe</button></form>
@elseif ($done)
<h1>You are unsubscribed</h1>
<p>We will not email this address again.</p>
@else
<h1>This link does not work</h1>
<p>Reply to the email you received and we will remove your address.</p>
@endif
@endsection
