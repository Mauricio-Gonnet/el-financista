<?php
declare(strict_types=1);

namespace Exploradores;

/**
 * Reglas de la prueba individual: una hoja por estudiante, con preguntas al azar del juego, que se corrige con la cámara.
 *
 * Quien faltó a la presentación oral recibe una versión más larga: 36 preguntas si los demás tienen 24.
 * Fuera de eso, todas las hojas de una prueba tienen la misma cantidad de preguntas, de los mismos temas y niveles; cambian las
 * preguntas y el orden. Se usan solo las de opción múltiple: en las de verdadero o falso conviene contestar al azar.
 * La hoja impresa lleva un código (número de prueba y de hoja) que no dice nada sobre las respuestas.
 */
final class Prueba
{
    public const MIN = 12;
    public const MAX = 24;
    public const PUNTAJE = ['mal' => 0.25, 'exigencia' => 55];
    public const LETRAS = 'ABCD';
    /** Más de una burbuja marcada: vale como incorrecta. */
    public const VARIAS = '*';

    /**
     * Medidas del cuadro de respuestas en milímetros, desde el centro del cuadrado negro de arriba a la izquierda.
     * Las usan el PDF y el lector (escaner.js). Si cambian, las hojas ya impresas dejan de leerse.
     */
    public const CUADRO = [
        'ancho' => 179.0, 'alto' => 54.0, 'marca' => 7.0,
        'columnas' => 4, 'filas' => 6, 'x' => 18.5, 'y' => 6.0, 'entreColumnas' => 42.5, 'entreFilas' => 7.2, 'entreBurbujas' => 7.6, 'radio' => 2.5,
        'tiraX' => 11.3, 'casilla' => 4.6, 'tiraAlto' => 3.4, 'casillas' => 34,
    ];

    /** El cuadro de la versión larga tiene tres filas más. */
    private const CUADRO_LARGO = ['alto' => 75.6, 'filas' => 9];
    public const LARGA_DESDE = 128;

    // ------------------------------------------------------------------ código

    /** Diez bits de control, para que una foto mala no se confunda con otra hoja. */
    public static function control(int $datos): int
    {
        $r = 0x3FF;
        for ($i = 21; $i >= 0; $i--) {
            $b = (($datos >> $i) & 1) ^ ($r >> 9);
            $r = ($r << 1) & 0x3FF;
            if ($b) {
                $r ^= 0x233;
            }
        }
        return $r;
    }

    /** Tira de casillas: 14 bits de la prueba, 8 de la hoja y 10 de control, entre dos casillas negras. */
    public static function tira(int $prueba, int $hoja): string
    {
        if ($prueba < 1 || $prueba > 0x3FFF || $hoja < 1 || $hoja > 0xFF) {
            throw new Error('No quedan números para más hojas.');
        }
        $d = ($prueba << 8) | $hoja;
        return '1' . str_pad(decbin(($d << 10) | self::control($d)), 32, '0', STR_PAD_LEFT) . '1';
    }

    // ------------------------------------------------------------------ armado

    /**
     * @param array $clase la clase con sus grupos
     * @param callable(array $preguntas, bool $larga): bool $entra dice si una hoja con esas preguntas se puede imprimir bien
     */
    public static function nueva(Juego $juego, int $idClase, array $clase, array $cfg, callable $entra): array
    {
        $n = $cfg['n'] ?? self::MAX;
        $mal = $cfg['mal'] ?? self::PUNTAJE['mal'];
        $exigencia = $cfg['exigencia'] ?? self::PUNTAJE['exigencia'];
        if (!is_int($n) || $n < self::MIN || $n > self::MAX) {
            throw new Error('La prueba puede tener entre ' . self::MIN . ' y ' . self::MAX . ' preguntas.');
        }
        if ((!is_int($mal) && !is_float($mal)) || $mal < 0 || $mal > 1) {
            throw new Error('Lo que resta una incorrecta tiene que estar entre 0 y 1.');
        }
        if (!is_int($exigencia) || $exigencia < 30 || $exigencia > 90) {
            throw new Error('La exigencia tiene que estar entre 30 y 90 %.');
        }
        $fecha = is_string($cfg['fecha'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $cfg['fecha']) : false;
        if (!$fecha) {
            throw new Error('Elegí la fecha de la prueba.');
        }
        $p = [
            'clase' => $idClase, 'titulo' => Clase::limpiar($cfg['titulo'] ?? '', 60) ?: 'Prueba individual', 'fecha' => $fecha->format('Y-m-d'),
            'n' => $n, 'puntaje' => ['mal' => (float)$mal, 'exigencia' => $exigencia],
            'plan' => self::plan($juego, $n), 'banco' => [], 'hojas' => [],
        ];
        self::completar($juego, $p, $clase, $entra);
        return $p;
    }

    /** Temas y niveles de la prueba, iguales para toda la clase. @return array<array{0:string,1:int}> */
    private static function plan(Juego $juego, int $n): array
    {
        $temas = array_column($juego->tablero['planetas'], 'nombre');
        $porPlaneta = $n >= 36 ? 3 : ($n >= 2 * count($temas) ? 2 : 1);
        $temas = array_merge(...array_fill(0, $porPlaneta, $temas));
        $temas = array_pad($temas, $n, 'General');
        $facil = (int)round($n / 3);
        $dificil = (int)round($n / 4);
        $niveles = [...array_fill(0, $facil, 1), ...array_fill(0, $dificil, 3), ...array_fill(0, $n - $facil - $dificil, 2)];
        shuffle($niveles);
        return array_map(null, $temas, $niveles);
    }

    /**
     * Deja a cada estudiante con la hoja que le toca: la larga si faltó al oral, la común si no.
     * Si cambió la asistencia, la hoja anterior queda guardada como reemplazada: se puede leer igual y vuelve a valer si el cambio se deshace.
     * Una hoja ya corregida solo se cambia si se pide para ese estudiante ($solo).
     * El texto de cada pregunta queda guardado en la prueba: si después cambia en el juego, las hojas impresas se siguen corrigiendo bien.
     *
     * @return array{nuevas:int[],recuperadas:int[]} números de las hojas para imprimir y de las que vuelven a valer
     */
    public static function completar(Juego $juego, array &$p, array $clase, callable $entra, ?string $solo = null): array
    {
        $por = [];
        foreach ($juego->preguntas() as $id => $q) {
            if ($q['tipo'] === 'om') {
                $por[$q['tema']][$q['nivel']][] = $id;
            }
        }
        $out = ['nuevas' => [], 'recuperadas' => []];
        $vigentes = self::vigentes($p);
        foreach ($clase['grupos'] as $eq => $g) {
            foreach ($g['estudiantes'] as $est => $s) {
                $est = (string)$est;
                $larga = $s['ausente'] ?? false;
                $actual = $vigentes[$est] ?? null;
                if ($solo !== null && $solo !== $est) {
                    continue;
                }
                if ($actual !== null && (self::esLarga($actual) === $larga || ($solo === null && $p['hojas'][$actual]['marcas'] !== null))) {
                    continue;
                }
                $otra = null;
                foreach ($p['hojas'] as $n => $h) {
                    if ($h['estudiante'] === $est && self::esLarga($n) === $larga) {
                        $otra = $n;
                    }
                }
                if ($otra !== null) {
                    self::valer($p, $otra);
                    $out['recuperadas'][] = $otra;
                    continue;
                }
                $numero = self::agregar($juego, $p, $por, $entra, $larga, ['estudiante' => $est, 'equipo' => $eq, 'nombre' => $s['nombre']]);
                self::valer($p, $numero);
                $out['nuevas'][] = $numero;
            }
        }
        if (!$p['hojas']) {
            throw new Error('Esa clase todavía no tiene estudiantes.');
        }
        return $out;
    }

    private static function agregar(Juego $juego, array &$p, array $por, callable $entra, bool $larga, array $quien): int
    {
        if ($larga) {
            $p['planLargo'] ??= self::plan($juego, self::cuantasLarga($p['n']));
        }
        $usados = array_filter(array_keys($p['hojas']), static fn ($n) => self::esLarga($n) === $larga);
        $numero = $usados ? max($usados) + 1 : ($larga ? self::LARGA_DESDE : 1);
        if (self::esLarga($numero) !== $larga) {
            throw new Error('No quedan números para más hojas.');
        }
        for ($intento = 0; ; $intento++) {
            $items = self::sortear($larga ? $p['planLargo'] : $p['plan'], $por);
            if ($entra(array_map(static fn ($i) => self::impresa($juego->pregunta($i[0]), $i[1]), $items), $larga)) {
                break;
            }
            if ($intento >= 200) {
                throw new Error('Esa cantidad de preguntas no entra en una hoja. Probá con menos.');
            }
        }
        foreach ($items as [$id]) {
            $q = $juego->pregunta($id);
            $p['banco'][$id] ??= ['texto' => $q['texto'], 'op' => $q['op'], 'ok' => $q['ok']];
        }
        $p['hojas'][$numero] = $quien + ['items' => $items, 'marcas' => null, 'corregida' => null];
        return $numero;
    }

    /** La versión larga se reconoce por el número de hoja, que también está en la tira de casillas. */
    public static function esLarga(int $hoja): bool
    {
        return $hoja >= self::LARGA_DESDE;
    }

    /** Preguntas de quien faltó al oral: una vez y media, 36 cuando los demás tienen 24. */
    public static function cuantasLarga(int $n): int
    {
        return intdiv($n * 3, 2);
    }

    public static function cuadro(bool $larga): array
    {
        return $larga ? self::CUADRO_LARGO + self::CUADRO : self::CUADRO;
    }

    /** Hace que una hoja sea la que vale para su estudiante. */
    private static function valer(array &$p, int $hoja): void
    {
        foreach ($p['hojas'] as $n => &$h) {
            if ($h['estudiante'] === $p['hojas'][$hoja]['estudiante']) {
                $h['reemplazada'] = $n !== $hoja;
            }
        }
    }

    /** @return array<string,int> la hoja que vale de cada estudiante, en el orden de la clase */
    public static function vigentes(array $p): array
    {
        $out = [];
        foreach ($p['hojas'] as $n => $h) {
            $out[$h['estudiante']] ??= $n;
            if (!($h['reemplazada'] ?? false)) {
                $out[$h['estudiante']] = $n;
            }
        }
        return $out;
    }

    /** Pasa a la clase la nota de la hoja que vale de cada estudiante. Devuelve los que ya no están en la clase. */
    public static function pasarNotas(int $id, array $p, array &$clase): array
    {
        $sin = [];
        foreach (self::vigentes($p) as $est => $n) {
            if (!Clase::recibirPrueba($clase, $id, (string)$est, self::resultado($p, $n)['nota'] ?? null)) {
                $sin[] = (string)$est;
            }
        }
        return $sin;
    }

    /** @return array<array{0:string,1:int[]}> pregunta y orden de sus opciones */
    private static function sortear(array $plan, array $por): array
    {
        foreach ($por as &$niveles) {
            foreach ($niveles as &$ids) {
                shuffle($ids);
            }
        }
        unset($niveles, $ids);
        $items = [];
        foreach ($plan as [$tema, $nivel]) {
            $id = array_pop($por[$tema][$nivel]);
            if ($id === null) {
                throw new Error("No hay suficientes preguntas de $tema.");
            }
            $orden = [0, 1, 2, 3];
            shuffle($orden);
            $items[] = [$id, $orden];
        }
        shuffle($items);
        return $items;
    }

    /** @return array{texto:string,op:string[]} la pregunta como sale en la hoja */
    private static function impresa(array $q, array $orden): array
    {
        return ['texto' => $q['texto'], 'op' => array_map(static fn ($k) => $q['op'][$k], $orden)];
    }

    public static function preguntas(array $p, int $hoja): array
    {
        return array_map(static fn ($i) => self::impresa($p['banco'][$i[0]], $i[1]), $p['hojas'][$hoja]['items']);
    }

    /** Letras correctas de una hoja. Solo para el docente. */
    public static function clave(array $p, int $hoja): string
    {
        return implode('', array_map(static fn ($i) => self::LETRAS[array_search($p['banco'][$i[0]]['ok'], $i[1], true)], $p['hojas'][$hoja]['items']));
    }

    // -------------------------------------------------------------- corrección

    /** Nota del 1 al 10: con el puntaje exigido se llega a 5, y desde ahí sube derecho hasta 10. */
    public static function nota(float $puntos, int $n, int $exigencia): float
    {
        $p = max(0.0, $puntos) / $n;
        $e = $exigencia / 100;
        if ($p < $e - 1e-9) {
            return min(4.9, round(1 + 4 * $p / $e, 1));
        }
        return round(5 + 5 * ($p - $e) / (1 - $e), 1);
    }

    /** @return array{bien:int,mal:int,blanco:int,puntos:float,nota:float}|null */
    public static function resultado(array $p, int $hoja): ?array
    {
        $marcas = $p['hojas'][$hoja]['marcas'];
        if ($marcas === null) {
            return null;
        }
        $clave = self::clave($p, $hoja);
        $bien = $blanco = 0;
        foreach (str_split($marcas) as $i => $m) {
            $bien += $m === $clave[$i] ? 1 : 0;
            $blanco += $m === '-' ? 1 : 0;
        }
        $n = strlen($clave);
        $mal = $n - $bien - $blanco;
        $puntos = round($bien - $mal * $p['puntaje']['mal'], 2);
        return ['bien' => $bien, 'mal' => $mal, 'blanco' => $blanco, 'puntos' => $puntos, 'nota' => self::nota($puntos, $n, $p['puntaje']['exigencia'])];
    }

    /**
     * Guarda lo marcado en una hoja: una letra por pregunta, '-' en blanco y '*' si marcó más de una. Con null se borra.
     * Si era una hoja reemplazada, vuelve a ser la que vale.
     */
    public static function corregir(array &$p, int $hoja, ?string $marcas, string $fecha): void
    {
        if (!isset($p['hojas'][$hoja])) {
            throw new Error('Esa hoja no es de esta prueba.');
        }
        if ($marcas !== null && !preg_match('/^[A-D*-]{' . count($p['hojas'][$hoja]['items']) . '}$/D', $marcas)) {
            throw new Error('No se leyeron bien las respuestas.');
        }
        $p['hojas'][$hoja]['marcas'] = $marcas;
        $p['hojas'][$hoja]['corregida'] = $marcas === null ? null : $fecha;
        if ($marcas !== null) {
            self::valer($p, $hoja);
        }
    }

    /** Lo que ve el docente. */
    public static function vista(int $id, array $p): array
    {
        $hoja = static function (int $n) use ($p): array {
            $h = $p['hojas'][$n];
            return ['n' => $n, 'larga' => self::esLarga($n), 'cuantas' => count($h['items']), 'estudiante' => $h['estudiante'], 'equipo' => $h['equipo'], 'nombre' => $h['nombre'], 'clave' => self::clave($p, $n),
                'marcas' => $h['marcas'], 'corregida' => $h['corregida'], 'resultado' => self::resultado($p, $n)];
        };
        $valen = array_values(self::vigentes($p));
        return ['id' => $id, 'clase' => $p['clase'], 'titulo' => $p['titulo'], 'fecha' => $p['fecha'], 'n' => $p['n'], 'larga' => self::cuantasLarga($p['n']), 'puntaje' => $p['puntaje'],
            'hojas' => array_map($hoja, $valen), 'reemplazadas' => array_map($hoja, array_values(array_diff(array_keys($p['hojas']), $valen)))];
    }
}
