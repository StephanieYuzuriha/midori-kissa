# Midori Kissa

Tienda online de matcha y té japonés. Proyecto final del CFGS Desarrollo de Aplicaciones Web (IES Ataúlfo Argenta, 2026-2027).

**Tecnologías:** PHP 8.3 (MVC propio, API REST), MySQL 8.0, Angular y Bootstrap, Docker Compose con HTTPS local.

## Requisitos

- Docker con Docker Compose (Docker Desktop en Windows y macOS).

## Puesta en marcha

1. Crear el archivo de configuración a partir del ejemplo, cambiar las contraseñas y escribir la clave de prueba de Stripe (ver [Pago con Stripe](#pago-con-stripe-modo-de-prueba)):

   ```bash
   cp .env.example .env
   ```

   En Windows: `copy .env.example .env`.

2. Construir y arrancar los contenedores:

   ```bash
   docker compose up -d --build
   ```

3. Abrir la tienda en <https://localhost>. Para comprobar que la API y la base de datos funcionan, <https://localhost/api/health> debe devolver `{"status":"ok"}`.

   El certificado es autofirmado, así que el navegador mostrará un aviso la primera vez; hay que aceptarlo para continuar. Las peticiones a `http://localhost` se redirigen a HTTPS.

## Pago con Stripe (modo de prueba)

El pago con tarjeta usa Stripe Checkout en modo de prueba, así que no se hace ningún cargo real. Se configura en el `.env`:

| Variable | Valor |
|---|---|
| `STRIPE_SECRET_KEY` | Clave secreta de prueba del panel de Stripe (*Desarrolladores → Claves de API*). Empieza por `sk_test_`. No se debe usar nunca una clave real ni subirla a GitHub. |
| `APP_URL` | Dirección de la tienda, a la que Stripe devuelve al cliente después de pagar. Por defecto, `https://localhost`. |

Si se cambia el `.env` con los contenedores en marcha, hay que ejecutar `docker compose up -d` para que el contenedor web lea los valores nuevos.

- Para pagar se usa la tarjeta de prueba `4242 4242 4242 4242`, con cualquier fecha futura y cualquier CVC.
- Si el cliente cancela en la página de Stripe, vuelve al carrito: el pedido se cancela, se repone el stock y los productos siguen en el carrito.
- Si el pago no se completa en unos 30 minutos, el pedido se cancela la próxima vez que se consultan los pedidos.
- Sin la clave, la tienda funciona, pero al tramitar un pedido muestra un aviso de que no se puede conectar con el sistema de pago y el pedido se cancela.

## Usuarios de prueba

El script SQL crea dos usuarias para probar la aplicación. No son credenciales reales.

| Rol | Email | Contraseña |
|---|---|---|
| Administradora | admin@midorikissa.test | Admin1234 |
| Clienta | cliente@midorikissa.test | Cliente1234 |

## Productos de prueba

El script SQL también crea 15 productos repartidos en las 4 categorías, entre ellos los utensilios para preparar matcha: 14 a la venta (tres de ellos agotados) y uno retirado. Sus imágenes son provisionales y están en `frontend/public/images/products`; se sustituirán por fotografías definitivas desde el panel de administración.

## Pedidos de prueba

Para que «Mis pedidos» y el panel de administración no salgan vacíos, el script SQL crea cuatro pedidos de la clienta de prueba, uno en cada estado: Entregado, Enviado, Pagado y Cancelado. No hay ninguno pendiente de pago. El stock de los productos ya tiene en cuenta esas ventas.

## Uso en GitHub Codespaces

Tras `docker compose up -d --build`, en la pestaña **Puertos** se abre el puerto **443** y se cambia su protocolo a **HTTPS** (clic derecho → *Change Port Protocol*).

Para que Stripe devuelva al cliente a la tienda, `APP_URL` del `.env` debe tener la dirección de ese puerto (la que aparece en la pestaña **Puertos**, sin `/` al final). Después hay que ejecutar `docker compose up -d`.

## Desarrollo del frontend

Con los contenedores arrancados, el servidor de desarrollo de Angular recarga los cambios al momento y redirige las llamadas a `/api` hacia el contenedor web:

```bash
cd frontend
npm install
npm start
```

La aplicación queda en el puerto 4200. Para ver los cambios en `https://localhost` hay que volver a construir la imagen con `docker compose up -d --build`.

## Base de datos

- El script `database/midori_kissa.sql` crea las tablas y se ejecuta solo la primera vez que se crea el volumen de datos.
- Para borrar los datos y volver a crear la base de datos desde el script:

  ```bash
  docker compose down -v
  docker compose up -d --build
  ```

- Para importar el script sin Docker (por ejemplo, para revisar la base de datos en MySQL Workbench), primero se crea una base de datos vacía y después se importa el script en ella. El script no crea la base de datos porque, con Docker, su nombre sale de `DB_NAME` en el `.env`:

  ```bash
  mysql -u root -p -e "CREATE DATABASE midori_kissa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  mysql -u root -p midori_kissa -e "source database/midori_kissa.sql"
  ```

## Estructura

```
backend/
  config/       configuración (lee las variables de entorno del .env)
  Controllers/  controladores de la API
  Core/         clases base: Database, Router, Response, Controller, Auth y Csrf
  Models/       modelos que acceden a la base de datos
  public/       punto de entrada de la API (index.php)
  Services/     conexión con Stripe Checkout (StripeService)
  routes.php    rutas de la API
database/       script SQL
docker/apache/  configuración de Apache (HTTP → HTTPS y alias /api)
frontend/       aplicación Angular con Bootstrap
```
