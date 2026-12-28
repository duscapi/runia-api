# Contrato de autenticación administrativa

Runia Control utiliza la sesión nativa de Laravel (`web`) en las rutas administrativas JSON y el endpoint CSRF de Sanctum. No se emiten tokens de propietario. Las rutas de licenciamiento son independientes, sin middleware de sesión ni CSRF, y utilizan su propia credencial de instalación.

## Configuración local

Backend: `http://127.0.0.1:8000`. La SPA Angular debe utilizar URL relativas, pasando las rutas al backend por su proxy. Ejemplo de `proxy.conf.json` para Angular CLI (builder moderno):

```json
{
  "/api/**": { "target": "http://127.0.0.1:8000", "secure": false, "changeOrigin": false },
  "/sanctum/**": { "target": "http://127.0.0.1:8000", "secure": false, "changeOrigin": false }
}
```

Configura `ng serve --proxy-config proxy.conf.json` **en el frontend**, no en Laravel. Mantén `localhost` o `127.0.0.1` de forma consistente en el navegador. No uses llamadas absolutas directas a otro origen. En producción usa HTTPS, sesión Secure, un único origen y restringe la administración a VPN/IP. Configura Nginx para enviar `/api/*` y `/sanctum/*` al backend sin perder Host. La configuración CORS del backend no permite acceso cross-origin.

## Endpoints

| Método | Ruta | Resultado |
| --- | --- | --- |
| GET | `/sanctum/csrf-cookie` | 204, establece cookie de sesión y XSRF-TOKEN |
| POST | `/api/v1/admin/login` | 200 usuario/sesión; 401 credenciales incorrectas; 422 datos inválidos |
| GET | `/api/v1/admin/me` | 200 usuario autenticado o 401 |
| POST | `/api/v1/admin/logout` | 204, invalida sesión y regenera CSRF |

Laravel genera un nuevo ID de sesión y CSRF al iniciar sesión. Las operaciones de escritura requieren el encabezado X-XSRF-TOKEN obtenido de la cookie (Angular HttpClient lo hace por defecto con rutas relativas). El identificador de sesión es HttpOnly y se conserva automáticamente en el navegador; no almacenar nada sensible en localStorage. Una sesión de propietario vence a los 30 minutos de inactividad por defecto y a las 8 horas absolutas, o al cambiar su contraseña. Solo hay una cuenta propietaria, no necesariamente un único navegador simultáneo. No existe endpoint de registro ni de recuperación pública. El comando `runia:owner --reset` revoca sesiones y tokens heredados.

## Prueba manual de seguridad

Con el servidor local iniciado:

```bash
curl -i http://127.0.0.1:8000/api/v1/admin/me
# Esperado: 401 JSON, sin redirección HTML.
curl -i -X POST http://127.0.0.1:8000/api/v1/admin/login \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"email":"owner@example.test","password":"example-only"}'
# Esperado: 419 (sin cookie ni token CSRF), no 200.
curl -i http://127.0.0.1:8000/sanctum/csrf-cookie
# Esperado: 204 y Set-Cookie.
```

Después abre `/docs`, inicia sesión con tu cuenta real, consulta `/admin/me`, cierra sesión y vuelve a consultar `/admin/me` (401). El JavaScript de Swagger realiza el paso CSRF automáticamente. Si falla, revisa las cookies y encabezados en Network del navegador. No se debe compartir la contraseña ni cookies de una sesión real.

## Versión 2.2.4: autenticación con 2FA y diagnóstico

El cuerpo de `POST /api/v1/admin/login` utiliza `email`, `password` y `code`.
`code` admite TOTP de seis dígitos o un código de recuperación de 32 caracteres hexadecimales.
Un código TOTP utilizado no se puede reutilizar. Tras configurar MFA, espere un nuevo código antes de ingresar.
Angular debe obtener `/sanctum/csrf-cookie` por el proxy de mismo origen, enviar el login con X-XSRF-TOKEN y comprobar `GET /api/v1/admin/me` antes de navegar al dashboard. Usar siempre el mismo host del frontend (localhost o 127.0.0.1). No almacenar tokens en localStorage.
`200` en login seguido de `401` en `/me` indica una sesión no persistente o inválida; `419` indica CSRF/sesión; `422` puede indicar 2FA inválido. Los logs de `artisan serve` no contienen el estado HTTP. Inspeccionar Network sin compartir cookies ni credenciales. Laravel y la conexión PostgreSQL están configurados en UTC. El registro de sesiones ahora escribe fechas explícitas; esto no prueba que el error de login original esté resuelto.
