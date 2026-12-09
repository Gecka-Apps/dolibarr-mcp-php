@extends('mcp.layout')

@section('title', __('Authorize application'))

@section('content')
    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21,11C21,16.55 17.16,21.74 12,23C6.84,21.74 3,16.55 3,11V5L12,1L21,5V11M12,21C15.75,20 19,15.54 19,11.22V6.3L12,3.18L5,6.3V11.22C5,15.54 8.25,20 12,21M10,17L6,13L7.41,11.59L10,14.17L16.59,7.58L18,9"/></svg>

    <h1>{{ __('Authorize :name', ['name' => $client->name]) }}</h1>

    <p class="muted center">
        {{ __(':name wants to use this MCP server on your behalf, with your Dolibarr rights and the permissions granted to you here.', ['name' => $client->name]) }}
    </p>

    <div class="panel">
        <p class="muted small">{{ __('Once authorized, you will be sent to') }}</p>
        <p>
            <strong class="host">{{ $redirectHost }}</strong>
            @if ($redirectsLocally)
                <span class="muted">({{ __('an application on this computer') }})</span>
            @endif
        </p>
        <p class="muted small">{{ $redirectUri }}</p>
    </div>

    <div class="panel">
        <p class="muted small">{{ __('Signed in as') }}</p>
        <p><strong>{{ $user->name ?? $user->login }}</strong> <span class="muted">({{ $user->login }})</span></p>
        <form method="POST" action="{{ route('passport.authorizations.switch') }}" class="switch">
            @csrf
            <input type="hidden" name="redirect" value="{{ $authorizationRequest }}">
            <button type="submit" class="link">{{ __('Not you? Use another account') }}</button>
        </form>
    </div>

    @if (count($scopes) > 0)
        <p class="small"><strong>{{ __('Permissions') }}</strong></p>
        <ul class="muted small">
            @foreach ($scopes as $scope)
                <li>{{ __($scope->description) }}</li>
            @endforeach
        </ul>
    @endif

    <div class="actions">
        <form method="POST" action="{{ route('passport.authorizations.deny') }}" id="denyForm">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="secondary">{{ __('Cancel') }}</button>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.approve') }}" id="authorizeForm">
            @csrf
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="primary" id="authorizeButton">{{ __('Authorize') }}</button>
        </form>
    </div>
@endsection

@push('scripts')
    <script>
        // A client that opened this page in a pop-up gets it closed once the
        // browser has left for the redirect URI.
        document.addEventListener('DOMContentLoaded', function () {
            var button = document.getElementById('authorizeButton');

            function closeWhenRedirected() {
                setTimeout(function () {
                    var check = setInterval(function () {
                        if (!window.location.href.includes('/oauth/authorize') ||
                            window.location.search.includes('code=') ||
                            window.location.search.includes('error=')) {
                            clearInterval(check);
                            window.close();
                        }
                    }, 100);

                    setTimeout(function () {
                        clearInterval(check);
                        window.close();
                    }, 5000);
                }, 200);
            }

            document.getElementById('authorizeForm').addEventListener('submit', function () {
                button.disabled = true;
                button.textContent = @json(__('Authorizing...'));
                closeWhenRedirected();
            });

            document.getElementById('denyForm').addEventListener('submit', function () {
                setTimeout(function () {
                    window.close();
                }, 200);
            });
        });
    </script>
@endpush
