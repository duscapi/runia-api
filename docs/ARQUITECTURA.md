# Arquitectura de Runia Control 2.2.4

## Organización

```text
app/
  Console/Commands/    # Claves, propietario, MFA, backups y chequeos
  Http/Controllers/    # Controladores Laravel; nombres estables
  Http/Middleware/     # OwnerOnly, AdminNetwork, SecurityHeaders
  Models/             # Usuario propietario
  Providers/          # Limitadores de solicitudes
  Services/           # Lógica compartida, auditoría, firma, cupos, TOTP
bootstrap/            # Arranque, middleware y excepciones
config/               # Configuración sin secretos
routes/
  api.php             # Entrada y health
  api/admin.php       # Administración privada
  api/licensing.php   # SDK y descarga autorizada
  console.php         # Scheduler
  web.php             # Swagger local, sin Blade ni login
 database/           # Migraciones originales, seeders y factories
 deploy/              # Scripts de infraestructura
 docs/                # Contratos, guías, verificadores e historial
 public/              # Punto de entrada y Swagger estático
 resources/swagger/   # HTML local de documentación
 storage/             # Solo directorios vacíos en la distribución
 tests/               # Unitarias y Feature
 tools/               # Pruebas aisladas e integración
```

Se mantiene PSR-4 `App\\`, la ubicación de servicios y controladores, y `docs/*Verifier.php`, porque el SDK y las pruebas usan estos nombres y rutas. No se ha hecho una migración masiva de namespaces. Se dividen las rutas sin variar su orden, métodos ni middleware. La documentación de instalación anterior se archiva en `historial/`; no debe seguirse como instrucciones actuales.

## Flujo

```mermaid
flowchart TD
  A[Angular propietario] --> B[Sesión web, CSRF y 2FA]
  B --> C[Rutas admin]
  D[SDK producto] --> E[API pública: firma y credencial]
  E --> F[Control de instalación, runtime y sesiones]
  C --> G[Servicios y transacciones]
  F --> G
  G --> H[(PostgreSQL)]
  G --> I[Firma Ed25519 privada]
  G --> J[Artefactos privados]
  K[Scheduler] --> G
```

Los módulos se organizan por responsabilidad en los controladores existentes: comercial (Admin, Sales, Renewal, Workspace), licenciamiento (Licensing, DeviceAccess, DeviceAdmin, CloudProvisioning, Transfer), distribución (Distribution), cuenta (OwnerAuth, OwnerSecurity) y notificaciones. Las tablas están divididas en esquemas `core`, `catalog`, `licensing`, `billing`, `distribution`, `security` y `public`. Los límites se serializan mediante bloqueos sobre licencia; las autorizaciones emitidas permanecen válidas hasta su vencimiento. La clave de firma y APP_KEY nunca son parte del código distribuido.
