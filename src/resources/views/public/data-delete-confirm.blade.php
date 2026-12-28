@extends('public.layout')

@section('title', __('preferences.delete_page.title'))

@section('styles')
        .delete-text { text-align: center; line-height: 1.6; }
        .delete-text + .delete-text { margin-top: 12px; }
        .btn-container { margin-top: 24px; }
@endsection

@section('content')
    <div class="header">
        <h1>{{ __('preferences.delete_page.title') }}</h1>
    </div>

    <div class="email-display">{{ $email }}</div>

    <p class="delete-text">{{ __('preferences.delete_page.text') }}</p>
    <p class="delete-text">{{ __('preferences.delete_page.kept') }}</p>

    {{-- Opening the emailed link erases nothing; this button does (applyDeletion) --}}
    <form method="POST" action="{{ $action }}">
        @csrf
        <div class="btn-container">
            <button type="submit" class="btn btn-danger">{{ __('preferences.delete_page.button') }}</button>
        </div>
    </form>
    <p class="info-text">{{ __('preferences.delete_page.note') }}</p>
@endsection
