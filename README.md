# El Financista híbrido

Versión web del juego de mesa El Financista: el tablero, las fichas y las casas siguen en la mesa; la app hace de banco, escribanía y pantalla para la tele.

- PHP 8.1+ y MariaDB/MySQL (o SQLite en local). Sin dependencias externas.
- `public/`: raíz web (teléfono `index.html`, tele `tv.html`, API `api.php`).
- `src/Engine.php`: motor de reglas. `src/Store.php`: base de datos.
- `data/financista.json`: tablero, precios, rentas, tarjetas y reglas de la casa.

Instalación: ver [INSTALAR.md](INSTALAR.md).
