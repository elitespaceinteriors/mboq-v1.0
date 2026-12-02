<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Elite Hub API · Swagger</title>
    <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">
    <style>
        body { margin: 0; background: #f5f6f8; }
        .topbar { display: none; }
        .swagger-ui .info { margin: 28px 0; }
        .swagger-ui .scheme-container { box-shadow: none; }
    </style>
</head>
<body>
<div id="swagger-ui"></div>
<script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
<script>
window.onload = () => {
    window.ui = SwaggerUIBundle({
        url: @json(route('docs.openapi')),
        dom_id: '#swagger-ui',
        deepLinking: true,
        displayRequestDuration: true,
        persistAuthorization: false,
        tryItOutEnabled: true,
        requestInterceptor: request => {
            request.credentials = 'same-origin';
            return request;
        },
        presets: [SwaggerUIBundle.presets.apis],
        layout: 'BaseLayout'
    });
};
</script>
</body>
</html>
