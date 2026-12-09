@extends('mcp.layout')

@section('title', __('Service unavailable'))

@section('content')
    <svg class="icon warning" viewBox="0 0 24 24" aria-hidden="true"><path d="M13,13H11V7H13M13,17H11V15H13M12,2A10,10 0 0,0 2,12A10,10 0 0,0 12,22A10,10 0 0,0 22,12A10,10 0 0,0 12,2Z"/></svg>

    <h1>{{ __('Service unavailable') }}</h1>

    <p class="muted center">{{ $message }}</p>
@endsection
