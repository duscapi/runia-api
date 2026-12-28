'use strict';

function xsrfToken() {
    const cookie = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='));
    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : null;
}

SwaggerUIBundle({
    url: '/docs/openapi.json',
    dom_id: '#swagger-ui',
    deepLinking: true,
    validatorUrl: null,
    persistAuthorization: false,
    docExpansion: 'list',
    requestInterceptor: async request => {
        const url = new URL(request.url, window.location.origin);
        if (url.origin !== window.location.origin) throw new Error('Origen no permitido.');
        request.credentials = 'same-origin';
        request.headers = request.headers || {};
        request.headers.Accept = 'application/json';
        const method = (request.method || 'GET').toUpperCase();
        if (url.pathname.startsWith('/api/v1/admin/') && !['GET','HEAD','OPTIONS'].includes(method)) {
            if (!xsrfToken() || url.pathname === '/api/v1/admin/login') {
                const response = await fetch('/sanctum/csrf-cookie', {credentials: 'same-origin', cache: 'no-store'});
                if (!response.ok) throw new Error('No fue posible inicializar CSRF.');
            }
            const token = xsrfToken();
            if (!token) throw new Error('Cookie CSRF no disponible.');
            request.headers['X-XSRF-TOKEN'] = token;
        }
        return request;
    },
});
