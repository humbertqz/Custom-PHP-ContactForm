# Configuración de la instalación

El módulo carga los valores base de .env.example, luego .env del cliente y finalmente las variables del proceso PHP definidas para las mismas claves. Usa APP_ENV=production con orígenes HTTPS y APP_BASE_PATH con la ruta de las cookies CSRF. APP_NAME, APP_TIMEZONE y APP_LOCALE identifican la instalación. Las fechas de sistemas se almacenan en UTC y los mensajes predeterminados están en español. APP_DEBUG jamás publica trazas.

## Correo

`MAIL_TO_ADDRESS`, `MAIL_CC` y `MAIL_BCC` admiten listas separadas por comas. Los formularios pueden sustituirlas mediante `mail.to`, `mail.cc` y `mail.bcc`. Las notificaciones usan el correo validado del visitante en `Reply-To`. El estado `completed` indica que el transporte aceptó el mensaje para entrega. Para confirmar que llegó, revisa el buzón.

### Función `mail()` de PHP

Añade estas variables al `.env` privado y sustituye las direcciones por las de tu sitio.

```dotenv
MAIL_ENABLED=true
MAIL_TRANSPORT=mail
MAIL_FROM_ADDRESS=formulario@tudominio.com
MAIL_TO_ADDRESS=contacto@tudominio.com
```

Usa un remitente autorizado por tu hosting. Este modo usa la configuración de correo de PHP y no requiere variables SMTP en el módulo. En macOS y Linux, PHP delega el envío al servicio local mediante `sendmail_path`. En MAMP, verifica la configuración del PHP que atiende el sitio. Si usas la cola, verifica también el PHP que ejecuta cron. El diagnóstico `php bin/healthcheck.php --check-connections` comprueba si la función está disponible. Comprueba la entrega con un envío de prueba a un buzón que controles. [Manual de PHP sobre mail()](https://www.php.net/manual/es/function.mail.php)

### SMTP autenticado

`MAIL_TRANSPORT=smtp` es el valor predeterminado. Establece `MAIL_ENABLED=true`, `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD` y un `MAIL_FROM_ADDRESS` autorizado. Usa `MAIL_ENCRYPTION=tls` para STARTTLS, habitualmente en el puerto 587, o `MAIL_ENCRYPTION=ssl` para SMTPS, habitualmente en el puerto 465.

### Confirmaciones

MAIL_CONFIRMATION_ENABLED activa respuestas de texto fijo y exige Turnstile y limitación persistente. Limita cada dirección validada mediante CONFIRMATION_MAX_PER_HOUR. El destinatario de la confirmación controla su dirección de entrada, así que conservar los límites y la protección CAPTCHA es importante. Las confirmaciones esperan a que se cumpla el criterio de entrega del formulario. Las plantillas de confirmación incluidas contienen texto fijo. Para evitar reflejar contenido hacia terceros, las plantillas de confirmación propias reciben únicamente UUID, formulario y hora. Las plantillas personalizadas de notificación requieren pares HTML y texto, por ejemplo templates/emails/sales.php y sales-text.php, y escape contextual de todos los valores del visitante.

## Almacenamiento y entrega

Activa DATABASE_ENABLED o GOOGLE_SHEETS_ENABLED según STORAGE_MODE. Configura los tres motores de persistencia de manera independiente mediante DB_DRIVER, QUEUE_DRIVER y RATE_LIMIT_DRIVER. Los motores MySQL y MariaDB reutilizan DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME y DB_PASSWORD. Para SQLite, DB_PATH y QUEUE_DB_PATH admiten rutas bajo storage/ sin segmentos ascendentes ni enlaces simbólicos. Usa la misma ruta para transacciones compartidas de database_first. La limitación SQLite usa storage/cache/rate.sqlite.

La cola está deshabilitada por defecto. Activa QUEUE_ENABLED solo si la instalación autoriza almacenamiento temporal. QUEUE_PROCESS_INLINE deja que la solicitud intente los trabajos nuevos. Cron sigue siendo necesario para progreso posterior. RETRY_INTERVALS_MINUTES se aplica después de cada intento, según RETRY_MAX_ATTEMPTS. QUEUE_MAX_RUN_SECONDS limita el inicio de trabajos nuevos, y cada transporte conserva sus propios timeouts. LOG_LEVEL controla Monolog. La limpieza aplica LOG_RETENTION_DAYS, LOCAL_RETENTION_DAYS y QUEUE_RETENTION_DAYS.

## Seguridad y mensajes

Configura secretos con un editor privado o variables de entorno. Genera RATE_LIMIT_KEY con el instalador o php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'. Define ALLOWED_ORIGINS explícitos, ajusta MAX_REQUEST_SIZE_KB en PHP y el servidor y configura TRUSTED_PROXIES solo si la infraestructura lo requiere. Configura TURNSTILE_ALLOWED_HOSTNAMES con nombres exactos, incluidos los de frontends separados.

Usa config/messages.php del cliente para sustituir entradas del paquete. Los campos del formulario pueden definir mensajes de éxito y validación. Los mensajes JavaScript de carga, espera y error de red se pueden personalizar con data-contact-loading, data-contact-checking, data-contact-error y data-contact-unavailable.
