<?php
declare(strict_types=1);

// Servidor de Exploradores del Sistema Solar.
use Exploradores\Almacen;
use Exploradores\Clase;
use Exploradores\Cuestionario;
use Exploradores\Error;
use Exploradores\HojaPrueba;
use Exploradores\Informe;
use Exploradores\Juego;
use Exploradores\PlanillaNotas;
use Exploradores\Prueba;
use Exploradores\Rubrica;
use Exploradores\Sesion;

$raiz = dirname(__DIR__, 2);
require "$raiz/src/Exploradores/Juego.php";
require "$raiz/src/Exploradores/Almacen.php";
require "$raiz/src/Exploradores/Clase.php";
require "$raiz/src/Exploradores/Sesion.php";

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function salir(array $d, int $codigo = 200): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

$config = is_file("$raiz/config.php") ? require "$raiz/config.php" : null;
if (!is_array($config)) {
    salir(['error' => 'Falta config.php.'], 500);
}
date_default_timezone_set($config['timezone'] ?? 'America/Montevideo');

const SUBIDAS = __DIR__ . '/subidas';
const TIPOS_VIDEO = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mp4', 'video/x-m4v' => 'mp4'];
/** Piezas ilustradas de cada lámina. Las del docente van a subidas/ y tienen prioridad sobre las que trae el juego en img/. */
function piezas(Juego $juego): array
{
    return [
        'naves' => array_map(static fn ($id) => "nave-$id", array_keys($juego->tablero['equipos'])),
        'etapas' => ['etapa-1', 'etapa-2', 'etapa-3'],
    ];
}

function imagenes(Juego $juego): array
{
    $out = [];
    $planetas = array_map(static fn ($n) => "planeta-$n", range(1, 8));
    foreach (array_merge($planetas, ...array_values(piezas($juego))) as $n) {
        foreach (['subidas', 'img'] as $dir) {
            if (is_file(__DIR__ . "/$dir/$n.png")) {
                $out[$n] = "$dir/$n.png?t=" . filemtime(__DIR__ . "/$dir/$n.png");
                break;
            }
        }
    }
    return $out;
}

const MAX_VIDEO = 500 * 1024 * 1024;

function ahora(): int
{
    return (int)(microtime(true) * 1000);
}

/** Video de introducción: el que subió el docente o, si no hay, el que viene con el juego. */
function video(): ?string
{
    foreach (['mp4', 'webm'] as $x) {
        if (is_file(SUBIDAS . "/intro.$x")) {
            return "subidas/intro.$x?t=" . filemtime(SUBIDAS . "/intro.$x");
        }
    }
    return is_file(__DIR__ . '/intro.mp4') ? 'intro.mp4?t=' . filemtime(__DIR__ . '/intro.mp4') : null;
}

/** Hojas de la presentación oral, una por planeta: planetas/1-mercurio.pdf, etc. */
function hojas(Juego $juego): array
{
    $out = [];
    foreach (glob(__DIR__ . '/planetas/[1-8]-*.pdf') ?: [] as $f) {
        $out[] = ['nombre' => $juego->tablero['planetas'][(int)basename($f) - 1]['nombre'], 'archivo' => 'planetas/' . basename($f)];
    }
    return $out;
}

$carpeta = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/';

try {
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $a = (string)($_GET['a'] ?? '');
    $in = $_GET;
    if ($post && !in_array($a, ['video_parte', 'imagen'], true)) {
        $cuerpo = json_decode((string)file_get_contents('php://input'), true);
        $in = array_merge($in, is_array($cuerpo) ? $cuerpo : []);
    }
    $texto = static fn (string $k): string => is_scalar($in[$k] ?? null) ? (string)$in[$k] : '';
    $codigo = strtoupper((string)preg_replace('/[^A-Za-z]/', '', $texto('g')));
    $clave = $texto('t');

    $lecturas = ['datos', 'estado', 'sesion', 'listar', 'informe', 'preguntas', 'version', 'clase', 'clase_pdf', 'clase_csv', 'rubrica_pdf', 'pruebas', 'prueba', 'prueba_pdf'];
    if (!$post && !in_array($a, $lecturas, true)) {
        salir(['error' => 'Pedido no válido.'], 405);
    }
    $juego = Juego::cargar($raiz);
    $docente = Sesion::vale($config);

    if ($a === 'datos') {
        salir(['version' => Juego::VERSION, 'manual' => is_file(__DIR__ . '/manual.pdf') ? 'manual.pdf?t=' . filemtime(__DIR__ . '/manual.pdf') : null, 'imagenes' => (object)imagenes($juego)] + $juego->tablero);
    }
    if ($a === 'sesion') {
        salir(['docente' => $docente, 'video' => video()]);
    }
    if ($a === 'entrar') {
        if (empty($config['admin_pass_hash'])) {
            salir(['error' => 'Falta configurar el usuario de administración en config.php.'], 400);
        }
        $bien = hash_equals((string)$config['admin_user'], $texto('usuario')) & (int)password_verify($texto('clave'), (string)$config['admin_pass_hash']);
        if (!$bien) {
            sleep(2);
            salir(['error' => 'Usuario o contraseña incorrectos.'], 403);
        }
        Sesion::abrir($config, $carpeta);
        salir(['ok' => true]);
    }

    $almacen = new Almacen($config, $juego);

    switch ($a) {
        // -------------------------------------------------- equipos y proyector
        case 'estado':
            $m = $almacen->marca($codigo);
            if ($m === null) {
                salir(['error' => 'No existe una partida con ese código.', 'falta' => true], 404);
            }
            if ($m['vence'] !== null && ahora() >= $m['vence']) {
                $almacen->cambiar($codigo, fn (array &$e) => $juego->avanzar($e, ahora()));
                $m = $almacen->marca($codigo);
            }
            if ($m !== null && $m['version'] === (int)($in['v'] ?? 0)) {
                salir(['v' => $m['version'], 'ahora' => ahora(), 'igual' => true]);
            }
            $p = $almacen->leer($codigo);
            if ($p === null) {
                salir(['error' => 'No existe una partida con ese código.', 'falta' => true], 404);
            }
            $rol = $p['estado']['claves'][$clave] ?? 'proyector';
            if ($texto('rol') === 'docente') {
                if (!$docente) {
                    salir(['error' => 'Entrá como docente.', 'sesion' => true], 403);
                }
                $rol = 'docente';
            }
            salir(['v' => $p['version'], 'ahora' => ahora(), 'app' => Juego::VERSION, 'yo' => $rol, 'docente' => $docente, 'video' => video(), 'partida' => $juego->vista($p['estado'], $rol)]);

        case 'unir':
            $nueva = bin2hex(random_bytes(16));
            $almacen->cambiar($codigo, function (array &$e) use ($juego, $in, $texto, $nueva): void {
                $juego->unir($e, $texto('equipo'), is_array($in['nombres'] ?? null) ? $in['nombres'] : [], $nueva);
            });
            salir(['ok' => true, 'clave' => $nueva]);

        case 'jugar':
            $almacen->cambiar($codigo, function (array &$e) use ($juego, $clave, $texto, $in): void {
                $eq = $e['claves'][$clave] ?? null;
                if ($eq === null) {
                    throw new Error('Este teléfono ya no está en la partida.');
                }
                match ($texto('que')) {
                    'tirar' => $juego->tirar($e, $eq, ahora()),
                    'responder' => $juego->responder($e, $eq, (int)$texto('opcion'), ahora()),
                    'decidir' => $juego->decidir($e, $eq, ($in['si'] ?? null) === true),
                    default => throw new Error('Pedido desconocido.'),
                };
            });
            salir(['ok' => true]);
    }

    // -------------------------------------------------------------- docente
    if (!$docente) {
        salir(['error' => 'Entrá como docente.', 'sesion' => true], 403);
    }
    switch ($a) {
        case 'salir':
            Sesion::cerrar($carpeta);
            salir(['ok' => true]);

        case 'listar':
            $almacen->preparar();
            salir(['partidas' => $almacen->listar(), 'clases' => $almacen->listarClases(), 'video' => video(), 'planetas' => hojas($juego)]);

        case 'crear':
            $almacen->preparar();
            $clase = null;
            if ((int)$texto('clase') > 0) {
                $c = $almacen->leerClase((int)$texto('clase')) ?? throw new Error('Esa clase ya no existe.');
                if (!$c['grupos']) {
                    throw new Error('Esa clase todavía no tiene grupos.');
                }
                $clase = ['id' => (int)$texto('clase'), 'nombre' => $c['nombre'], 'grupos' => Clase::previstos($c)];
            }
            salir(['codigo' => $almacen->crear(is_array($in['cfg'] ?? null) ? $in['cfg'] : [], $clase)]);

        case 'borrar':
            $almacen->borrar($codigo);
            salir(['ok' => true]);

        case 'control':
            $almacen->cambiar($codigo, function (array &$e) use ($almacen, $juego, $texto, $in): void {
                $eq = $texto('equipo');
                if ($eq !== '' && !isset($e['equipos'][$eq])) {
                    throw new Error('Ese equipo no está en la partida.');
                }
                match ($texto('que')) {
                    'ronda' => $juego->abrirRonda($e, ahora()),
                    'cerrar' => $juego->cerrarRespuestas($e),
                    'pausa' => $juego->pausar($e, ahora()),
                    'terminar' => $juego->terminar($e),
                    'mostrar' => $juego->mostrar($e, $texto('pantalla'), ahora()),
                    'destacar' => $juego->destacar($e, $eq),
                    'quitar' => $juego->quitarEquipo($e, $eq),
                    'liberar' => $e['equipos'][$eq]['liberado'] = true,
                    'nombres' => $e['equipos'][$eq]['integrantes'] = Juego::limpiarNombres(is_array($in['nombres'] ?? null) ? $in['nombres'] : []),
                    default => throw new Error('Pedido desconocido.'),
                };
                if ($texto('que') === 'terminar' && isset($e['clase'])) {
                    $energias = array_map(static fn ($q) => Juego::resumen($q)['total'], $e['equipos']);
                    $almacen->guardarClase($e['clase']['id'], function (array &$c) use ($e, $energias): void {
                        Clase::recibirJuego($c, $e['codigo'], $energias, date('Y-m-d'));
                    });
                }
            });
            salir(['ok' => true]);

        // ------------------------------------------------ clases y calificaciones
        case 'clase_crear':
            $almacen->preparar();
            salir(['id' => $almacen->crearClase(Clase::nueva($texto('nombre')))]);

        case 'clase_borrar':
            $almacen->borrarClase((int)$texto('id'));
            salir(['ok' => true]);

        case 'clase_cambiar':
            $c = $almacen->cambiarClase((int)$texto('id'), function (array &$c) use ($juego, $texto, $in): void {
                $lista = static fn (string $k): array => is_array($in[$k] ?? null) ? $in[$k] : [];
                match ($texto('que')) {
                    'nombre' => $c['nombre'] = Clase::nombre($texto('nombre')),
                    'grupos' => Clase::armar($c, $lista('grupos'), (int)$texto('armado'), array_keys($juego->tablero['equipos'])),
                    'pesos' => Clase::pesos($c, $lista('pesos')),
                    'nota' => Clase::calificar($c, $texto('equipo'), $texto('estudiante'), $texto('criterio'), $in['nota'] ?? null),
                    'asistencia' => Clase::asistencia($c, $texto('equipo'), $texto('estudiante'), ($in['ausente'] ?? null) === true, ($in['sinPrueba'] ?? null) === true),
                    'obs' => Clase::observar($c, $texto('equipo'), $texto('texto')),
                    'corregir' => Clase::corregir($c, $texto('equipo'), $in['nota'] ?? null),
                    default => throw new Error('Pedido desconocido.'),
                };
            });
            salir(['clase' => Clase::vista($c), 'app' => Juego::VERSION]);

        case 'clase':
        case 'clase_pdf':
        case 'rubrica_pdf':
        case 'clase_csv':
            $almacen->preparar();
            $c = $almacen->leerClase((int)$texto('id'));
            if ($c === null) {
                salir(['error' => 'Esa clase ya no existe.', 'falta' => true], 404);
            }
            require "$raiz/src/Exploradores/Rubrica.php";
            if ($a === 'clase') {
                salir(['clase' => Clase::vista($c), 'criterios' => Clase::CRITERIOS, 'opcionales' => Clase::OPCIONALES, 'rubrica' => Rubrica::leer($raiz), 'app' => Juego::VERSION]);
            }
            if ($a === 'rubrica_pdf') {
                (new Rubrica(Rubrica::leer($raiz)))->crear(Clase::pesosDe($c))->Output('D', 'rubrica-presentacion-oral.pdf');
                exit;
            }
            require "$raiz/src/Exploradores/PlanillaNotas.php";
            $archivo = 'notas-' . (trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($c['nombre'])), '-') ?: 'clase');
            if ($a === 'clase_pdf') {
                (new PlanillaNotas($juego, $c, date('d/m/Y')))->crear()->Output('D', "$archivo.pdf");
                exit;
            }
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"$archivo.csv\"");
            echo PlanillaNotas::csv($juego, $c);
            exit;

        // ------------------------------------------------ pruebas individuales
        case 'pruebas':
        case 'prueba':
        case 'prueba_pdf':
        case 'prueba_crear':
        case 'prueba_completar':
        case 'prueba_corregir':
        case 'prueba_borrar':
            $almacen->preparar();
            require "$raiz/src/Exploradores/HojaPrueba.php";
            $id = (int)$texto('id');
            if ($a === 'pruebas') {
                $lista = [];
                foreach ($almacen->pruebasDe($id) as $n => $p) {
                    $lista[] = Prueba::vista($n, $p);
                }
                salir(['pruebas' => $lista, 'cuadros' => [Prueba::cuadro(false), Prueba::cuadro(true)], 'app' => Juego::VERSION, 'puntaje' => Prueba::PUNTAJE, 'min' => Prueba::MIN, 'max' => Prueba::MAX, 'hoy' => date('Y-m-d')]);
            }
            $entra = [new HojaPrueba(), 'entra'];
            if ($a === 'prueba_crear') {
                $c = $almacen->leerClase($id) ?? throw new Error('Esa clase ya no existe.');
                $p = Prueba::nueva($juego, $id, $c, is_array($in['cfg'] ?? null) ? $in['cfg'] : [], $entra);
                salir(['prueba' => Prueba::vista($almacen->crearPrueba($p), $p)]);
            }
            if ($a === 'prueba_borrar') {
                $almacen->borrarPrueba($id);
                salir(['ok' => true]);
            }
            if ($a === 'prueba_completar') {
                $r = [];
                $p = $almacen->cambiarPrueba($id, function (array &$p, array &$c) use ($id, $juego, $entra, $texto, &$r): void {
                    $r = Prueba::completar($juego, $p, $c, $entra, $texto('estudiante') ?: null);
                    Prueba::pasarNotas($id, $p, $c);
                });
                salir(['prueba' => Prueba::vista($id, $p)] + $r);
            }
            if ($a === 'prueba_corregir') {
                $marcas = is_string($in['marcas'] ?? null) ? $in['marcas'] : null;
                $enClase = true;
                $p = $almacen->cambiarPrueba($id, function (array &$p, array &$c) use ($id, $texto, $marcas, &$enClase): void {
                    $hoja = (int)$texto('hoja');
                    Prueba::corregir($p, $hoja, $marcas, date('Y-m-d'));
                    $enClase = !in_array($p['hojas'][$hoja]['estudiante'], Prueba::pasarNotas($id, $p, $c), true);
                });
                salir(['prueba' => Prueba::vista($id, $p), 'enClase' => $enClase]);
            }
            $p = $almacen->leerPrueba($id);
            if ($p === null) {
                salir(['error' => 'Esa prueba ya no existe.', 'falta' => true], 404);
            }
            $c = $almacen->leerClase($p['clase']);
            if ($a === 'prueba') {
                salir(['prueba' => Prueba::vista($id, $p), 'clase' => $c['nombre'] ?? '']);
            }
            $hojas = array_values(Prueba::vigentes($p));
            if ($texto('hojas') !== '') {
                $hojas = array_values(array_intersect(array_keys($p['hojas']), array_map('intval', explode(',', $texto('hojas')))));
            }
            if (!$hojas) {
                salir(['error' => 'Esa hoja no es de esta prueba.'], 404);
            }
            (new HojaPrueba($p['titulo']))->crear($id, $p, $c['nombre'] ?? '', $hojas)->Output('D', 'prueba-' . $id . (count($hojas) === 1 ? "-hoja-{$hojas[0]}" : '') . '.pdf');
            exit;

        case 'informe':
            $p = $almacen->leer($codigo);
            if ($p === null || !$p['estado']['ronda']) {
                salir(['error' => 'Todavía no hay resultados.'], 404);
            }
            require "$raiz/src/Exploradores/Informe.php";
            $e = $p['estado'];
            $eq = $texto('equipo');
            $pdf = new Informe($juego, $e, date('d/m/Y'));
            if ($eq !== '') {
                if (!isset($e['equipos'][$eq])) {
                    salir(['error' => 'Ese equipo no está en la partida.'], 404);
                }
                $pdf->equipo($eq);
                $archivo = 'exploradores-' . strtolower((string)preg_replace('/[^A-Za-z]/', '', strtr($juego->nombre($eq), ['ó' => 'o'])));
            } else {
                $pdf->clase();
                foreach ($juego->ranking($e) as $id) {
                    $pdf->equipo($id);
                }
                $archivo = 'exploradores-todos';
            }
            $pdf->Output('D', "$archivo-$codigo.pdf");
            exit;

        case 'version':
        case 'actualizar':
            require "$raiz/src/Updater.php";
            $u = new \Financista\Updater($raiz, (string)($config['github_repo'] ?? 'Mauricio-Gonnet/el-financista'), (string)($config['github_token'] ?? ''), 'exploradores');
            try {
                if ($a === 'version') {
                    $ultima = $u->latest();
                    salir(['app' => Juego::VERSION, 'nueva' => $u->pending($ultima['sha']), 'fecha' => $ultima['date'] ? date('d/m/Y H:i', strtotime($ultima['date'])) : '']);
                }
                @set_time_limit(180);
                salir(['archivos' => $u->update()]);
            } catch (RuntimeException $x) {
                salir(['error' => $x->getMessage()], 502);
            }

        case 'preguntas':
            require "$raiz/src/Exploradores/Cuestionario.php";
            Cuestionario::crear($juego)->Output('D', Cuestionario::ARCHIVO);
            exit;

        case 'video_parte':
            // El video llega en partes chicas, para no depender del límite de subida del hosting.
            $desde = (int)$texto('desde');
            $f = SUBIDAS . '/intro.parte';
            if ($desde === 0) {
                @unlink($f);
            }
            clearstatcache();
            if ((is_file($f) ? filesize($f) : 0) !== $desde) {
                throw new Error('La subida se cortó. Probá de nuevo.');
            }
            $datos = (string)file_get_contents('php://input');
            if ($desde + strlen($datos) > MAX_VIDEO) {
                @unlink($f);
                throw new Error('El video pesa más de 500 MB.');
            }
            if ($datos === '' || file_put_contents($f, $datos, FILE_APPEND | LOCK_EX) === false) {
                throw new Error('No se pudo guardar el video en el servidor.');
            }
            if ($texto('fin') === '1') {
                $tipo = (new finfo(FILEINFO_MIME_TYPE))->file($f);
                if (!isset(TIPOS_VIDEO[$tipo])) {
                    @unlink($f);
                    throw new Error('El archivo tiene que ser un video MP4 o WebM.');
                }
                @unlink(SUBIDAS . '/intro.mp4');
                @unlink(SUBIDAS . '/intro.webm');
                rename($f, SUBIDAS . '/intro.' . TIPOS_VIDEO[$tipo]);
            }
            salir(['ok' => true, 'video' => video()]);

        case 'imagen':
            $nombre = $texto('nombre');
            if (!in_array($nombre, array_merge(...array_values(piezas($juego))), true)) {
                throw new Error('Esa imagen no es del juego.');
            }
            $datos = (string)file_get_contents('php://input');
            $info = strlen($datos) <= 2 * 1024 * 1024 ? @getimagesizefromstring($datos) : false;
            if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 640 || $info[1] > 640) {
                throw new Error('La imagen no es válida.');
            }
            if (file_put_contents(SUBIDAS . "/$nombre.png", $datos, LOCK_EX) === false) {
                throw new Error('No se pudo guardar la imagen en el servidor.');
            }
            salir(['ok' => true]);

        case 'imagen_quitar':
            foreach (piezas($juego)[$texto('lamina')] ?? [] as $n) {
                @unlink(SUBIDAS . "/$n.png");
            }
            salir(['ok' => true]);

        case 'video_quitar':
            foreach (['mp4', 'webm', 'parte'] as $x) {
                @unlink(SUBIDAS . "/intro.$x");
            }
            salir(['ok' => true]);
    }
    salir(['error' => 'Pedido desconocido.'], 400);
} catch (Error $x) {
    salir(['error' => $x->getMessage()], 400);
} catch (Throwable $x) {
    error_log('[exploradores] ' . $x);
    salir(['error' => 'Error del servidor. Probá de nuevo.'], 500);
}
