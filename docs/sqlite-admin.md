# Consultar los mensajes desde el panel

El panel permite iniciar sesión con una cuenta por instalación. La bandeja consulta la base de mensajes configurada en `DB_DRIVER` (`sqlite`, `mysql` o `mariadb`) y muestra la fecha, el formulario, los datos de contacto, el mensaje y los campos adicionales como UTM.

## Activar la cuenta

1. Usa la versión 1.1.0 del módulo. Si el sitio ya está instalado, sigue la actualización selectiva de abajo.
2. En tu computadora, abre Terminal y navega a la carpeta privada del ZIP extraído. Ejecuta `php bin/admin-password.php` y escribe una contraseña exclusiva para este panel. El comando imprime la línea `ADMIN_PASSWORD_HASH` lista para copiar.
3. En el File Manager del hosting, abre el archivo privado `contact-module/.env`. Agrega estas líneas y usa el hash generado, con las comillas simples.

~~~ini
ADMIN_ENABLED=true
ADMIN_USERNAME=operador
ADMIN_PASSWORD_HASH='PEGA_AQUÍ_EL_HASH_GENERADO'
~~~

Elige un usuario de 3 a 64 caracteres alfanuméricos. También puedes usar punto, guion, guion bajo y arroba. El archivo `.env` guarda el hash de la contraseña. Para cambiarla, genera otro hash y reemplaza el valor. El cambio invalida las sesiones anteriores.

4. Abre `https://tudominio.com/contact/admin.php` y entra con el usuario y la contraseña que elegiste. Puedes cerrar la sesión con el botón de la bandeja.

El inicio de sesión requiere `RATE_LIMIT_ENABLED=true`, una `RATE_LIMIT_KEY` válida y las tablas de `RATE_LIMIT_DRIVER` inicializadas. Este motor puede ser distinto al de los mensajes. En hosting público, el servidor PHP debe recibir la señal HTTPS del servidor web. El panel queda desactivado por defecto. Usa `ADMIN_ENABLED=false` para desactivarlo.

## Usar el panel sin SQLite

Para guardar y consultar mensajes en MySQL, configura el `.env` privado con los valores de la base indicada en [Bases de datos](database.md).

~~~ini
DATABASE_ENABLED=true
DB_DRIVER=mysql
RATE_LIMIT_DRIVER=mysql
# Si QUEUE_ENABLED=true, configura también QUEUE_DRIVER=mysql.
~~~

Usa `mariadb` en lugar de `mysql` si corresponde. Ambos requieren `pdo_mysql`. Aplica la configuración con `php bin/migrate.php`. Si cambias de motor, los mensajes previos siguen en su base original hasta que los migres.

Si usas Google Sheets, puedes agregar `ADMIN_GOOGLE_SPREADSHEET_ID` al `.env` con el ID que aparece entre `/d/` y `/edit` en la URL de la hoja. El panel muestra el enlace tras iniciar sesión y la hoja conserva sus permisos de Google. Con `STORAGE_MODE=email_only`, el panel indica que los mensajes se consultan desde el buzón de notificaciones. En ambos modos puedes usar MySQL o MariaDB solo para limitar los intentos de inicio de sesión.

## Agregar el panel a un sitio que ya funciona

Extrae el ZIP actualizado en una carpeta de trabajo. Copia los siguientes archivos en sus rutas correspondientes de la instalación, conservando el `.env` y la carpeta `storage/` del sitio.

- `contact-module/.env.example`
- `contact-module/src/Config/ConfigLoader.php`
- `contact-module/src/Config/ConfigValidator.php`
- `contact-module/src/Database/Connection.php`
- `contact-module/src/Http/AdminPanel.php`
- `contact-module/templates/admin.php`
- `public_html/contact/admin.php`
- `public_html/contact/loader.php`

En la instalación por alias de Apache, usa las dos rutas web en `contact/public/`. Agrega las credenciales a tu `.env` existente. El panel usa las tablas actuales y puede consultar los mensajes guardados previamente en la base configurada. [Instalación rápida](quick-cpanel.md)
