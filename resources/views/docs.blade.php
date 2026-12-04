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
    <script src="https://cdn.jsdelivr.net/npm/@scalar/api-reference"></script>
    <script>
        // "Try it" sends the requests to this same server, whatever its domain.
        Scalar.createApiReference('#app', {
            url: @json(route('docs.contract'), JSON_UNESCAPED_SLASHES),
            servers: [{ url: window.location.origin + '/api/v1' }],
            hideClientButton: false,
        });
    </script>
</body>
</html>
