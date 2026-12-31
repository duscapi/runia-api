# Runia Control

Backend API-only: Laravel 13, PostgreSQL, autenticación de propietario con sesión HttpOnly y CSRF, documentación Swagger estática local. No añadir Node.js, npm, Vite, SQLite, registro público ni interfaces de administración al backend. La SPA Angular se desarrolla como proyecto separado.

Excepción pedida por el propietario: un producto puede abrir cuentas gratis para sus clientes (`licensing/signup`, docs/CUENTAS-GRATIS.md). No crea usuarios de Runia ni da nada de pago.

Mantener la API de licenciamiento independiente de la sesión del propietario, preservar las migraciones ya aplicadas, y no almacenar secretos en el repositorio. Consultar README.md y docs/AUTH_ANGULAR.md. Ejecutar pruebas únicamente contra la base aislada runia_control_test; no usar migrate:fresh en una base real.
