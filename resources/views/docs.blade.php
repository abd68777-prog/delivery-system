<!DOCTYPE html>
<html lang="ar">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Delivery System API</title>
</head>
<body>
    <div id="app"></div>
    {{-- Pinned and checked by its hash (DocsController::SCALAR_INTEGRITY). --}}
    <script src="{{ $script }}" integrity="{{ $integrity }}" crossorigin="anonymous" nonce="{{ $nonce }}"></script>
    <script nonce="{{ $nonce }}">
        // "Try it" sends the requests to this same server, whatever its domain.
        Scalar.createApiReference('#app', {
            url: @json(route('docs.contract'), JSON_UNESCAPED_SLASHES),
            servers: [{ url: window.location.origin + '/api/v1' }],
            hideClientButton: false,
            withDefaultFonts: false,
            telemetry: false,
        });
    </script>
</body>
</html>
