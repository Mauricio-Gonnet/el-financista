# El Financista: instalación en cPanel

El servidor baja el juego directamente de GitHub, así que no hace falta descargar ningún zip en la compu.

## Antes de empezar

- El subdominio `financista.materialesdefisica.com` con raíz del documento en `financista/public`.
- La base de datos `material_financista` con su usuario y contraseña (ya existe; no se borra).
- HTTPS activo (cPanel > SSL/TLS Status > Run AutoSSL).

## Instalar (una sola vez)

1. En el Administrador de archivos, dentro de `financista.materialesdefisica.com`, creá la carpeta `financista` y, adentro, la carpeta `public`.
2. Dentro de `financista/public`, creá un archivo nuevo llamado `instalar.php`.
3. Editalo, pegá el contenido de `instalar.php` de este repositorio y guardá.
4. Abrí `https://financista.materialesdefisica.com/instalar.php`, completá el formulario (base de datos y un usuario y contraseña de administración que elegís en ese momento) y tocá **Instalar**.
5. El instalador baja el juego, crea `config.php` y se borra solo.

## Actualizar

Entrá a `https://financista.materialesdefisica.com/admin.php` con tu usuario y contraseña de administración y tocá **Actualizar ahora**. No toca `config.php`, la base ni las partidas.

## Imágenes

Las fotos de los lotes van en `public/img/` con nombres `lote-NN-vacio.jpg`, `lote-NN-1casa.jpg`, `lote-NN-2casas.jpg`, `lote-NN-3casas.jpg`, `lote-NN-4casas.jpg` y `lote-NN-palacio.jpg` (NN con dos cifras). Si se suben al repositorio, el botón Actualizar las instala.

## Exploradores del Sistema Solar

Juego de aula aparte, en `/exploradores`. Se actualiza desde su propia administración, con su botón **Actualizar ahora** (el de `admin.php` actualiza solo El Financista), y usa la misma base, con sus propias tablas (`exp_partidas` y `exp_clases`, que se crean solas).

- Administración: `/exploradores/admin` (el mismo usuario y contraseña que `admin.php`). Reúne todo lo de abajo y los PDF.
- Teléfonos de los equipos: `/exploradores`
- Docente: `/exploradores/docente.html` (el mismo usuario y contraseña de administración)
- Proyector: `/exploradores/proyector.html`
- Grupos y calificaciones: `/exploradores/clases.html`. Los nombres y las notas están solo en la base de datos y solo se ven con la sesión de administración.

Para usar una dirección propia (`exploradores.tudominio.com`), creá en cPanel el subdominio con la raíz del documento en `financista/public/exploradores`, dentro de la carpeta donde está instalado. Usa los mismos archivos, la misma base; las direcciones de arriba siguen funcionando.

El video de introducción viene con el juego (`public/exploradores/intro.mp4`). Desde la página del docente se puede subir otro, que las actualizaciones no tocan. Las naves y las construcciones también se suben desde ahí, como dos láminas que el juego corta solo.

Las preguntas están en `data/exploradores/preguntas.json`.

## Para desarrolladores

- Pruebas de Exploradores: `php tests/ExploradoresTest.php` y `php tests/ClaseTest.php`.

- Pruebas del motor: `php tests/EngineTest.php`.
- Servidor local: `php -S 127.0.0.1:8099 -t public` con un `config.php` que use `'db_dsn' => 'sqlite:' . __DIR__ . '/dev.sqlite'`.
