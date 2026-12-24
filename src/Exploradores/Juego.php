<?php
declare(strict_types=1);

namespace Exploradores;

final class Error extends \RuntimeException
{
}

/**
 * Reglas de Exploradores del Sistema Solar.
 * Trabaja sobre un arreglo con el estado de la partida. Los tiempos van en milisegundos.
 */
final class Juego
{
    public const VERSION = '1.16';
    /** Pausa entre la tirada y la pregunta, para que se vean avanzar las naves. */
    public const ESPERA_VIAJE = 6000;
    public const TIEMPO_TIRAR = 20000;
    /** Margen para respuestas que salieron a tiempo pero tardaron en llegar. */
    public const MARGEN_RED = 1200;

    /** @var array<string,array> */
    private array $preguntas = [];

    public function __construct(public readonly array $tablero, array $preguntas)
    {
        foreach ($preguntas as $p) {
            $this->preguntas[$p['id']] = $p;
        }
    }

    public static function cargar(string $raiz): self
    {
        $leer = static fn (string $f): array => json_decode((string)file_get_contents("$raiz/data/exploradores/$f"), true, 32, JSON_THROW_ON_ERROR);
        return new self($leer('tablero.json'), $leer('preguntas.json'));
    }

    /** @return array<string,array> */
    public function preguntas(): array
    {
        return $this->preguntas;
    }

    public function pregunta(string $id): ?array
    {
        return $this->preguntas[$id] ?? null;
    }

    // ------------------------------------------------------------ preparación

    /** @param array{id:int,nombre:string,grupos:array}|null $clase si viene, solo juegan sus grupos y los nombres salen de ahí */
    public function nueva(string $codigo, array $cfg, ?array $clase = null): array
    {
        $elegir = static fn (string $k, array $ok, int $def): int => in_array((int)($cfg[$k] ?? $def), $ok, true) ? (int)($cfg[$k] ?? $def) : $def;
        return [
            'codigo' => $codigo,
            'fase' => 'espera',
            'cfg' => [
                'dados' => $elegir('dados', [1, 2], 2),
                'vueltas' => $elegir('vueltas', [1, 2, 3, 4, 5], 5),
                'segundos' => $elegir('segundos', [30, 45, 60, 90], 45),
            ],
            'clase' => $clase === null ? null : ['id' => $clase['id'], 'nombre' => $clase['nombre']],
            'previstos' => $clase['grupos'] ?? null,
            'ronda' => 0,
            'equipos' => [],
            'claves' => [],
            'lugares' => [],
            'usadas' => [],
            'jugada' => [],
            'puestos' => [],
            'inicia' => null,
            'termina' => null,
            'pausa' => null,
            'ultima' => false,
            'pantalla' => 'portada',
            'pantallaEn' => 0,
            'destacada' => null,
        ];
    }

    /** @param string[] $nombres */
    public function unir(array &$e, string $equipo, array $nombres, string $clave): void
    {
        if (!isset($this->tablero['equipos'][$equipo])) {
            throw new Error('Ese equipo no existe.');
        }
        if ($e['fase'] === 'fin') {
            throw new Error('Esta partida ya terminó.');
        }
        $actual = $e['equipos'][$equipo] ?? null;
        if ($actual !== null) {
            if (empty($actual['liberado'])) {
                throw new Error('Ese equipo ya está ocupado. Elijan otro.');
            }
            // El docente habilitó cambiar de teléfono: se conserva todo y se cambia la clave.
            $e['claves'] = array_filter($e['claves'], static fn ($c) => $c !== $equipo);
            $e['claves'][$clave] = $equipo;
            $e['equipos'][$equipo]['liberado'] = false;
            return;
        }
        if ($e['fase'] !== 'espera') {
            throw new Error('La partida ya empezó.');
        }
        if (isset($e['previstos'])) {
            $nombres = $e['previstos'][$equipo]['integrantes'] ?? throw new Error('Ese equipo no está en esta clase.');
        }
        $e['equipos'][$equipo] = [
            'integrantes' => self::limpiarNombres($nombres),
            'pasos' => 0,
            'energia' => $this->tablero['reglas']['inicio'],
            'invertida' => 0,
            'registro' => [],
            'liberado' => false,
        ];
        $e['claves'][$clave] = $equipo;
    }

    /** @return string[] */
    public static function limpiarNombres(array $nombres): array
    {
        $out = [];
        foreach ($nombres as $n) {
            if (!is_string($n)) {
                continue;
            }
            $n = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $n));
            if ($n !== '') {
                $out[] = mb_substr($n, 0, 60);
            }
        }
        if (!$out) {
            throw new Error('Escriban el nombre y apellido de al menos un integrante.');
        }
        if (count($out) > 8) {
            throw new Error('Pueden ser hasta 8 integrantes por equipo.');
        }
        return $out;
    }

    public function quitarEquipo(array &$e, string $equipo): void
    {
        if ($e['fase'] !== 'espera') {
            throw new Error('Solo se puede quitar un equipo antes de empezar.');
        }
        unset($e['equipos'][$equipo]);
        $e['claves'] = array_filter($e['claves'], static fn ($c) => $c !== $equipo);
    }

    // ------------------------------------------------------------------ rondas

    public function abrirRonda(array &$e, int $ahora): void
    {
        if (!in_array($e['fase'], ['espera', 'resultados'], true)) {
            throw new Error('Todavía no terminó la ronda.');
        }
        if (!$e['equipos']) {
            throw new Error('Todavía no entró ningún equipo.');
        }
        if ($e['ultima']) {
            throw new Error('Ya se completaron las vueltas. Falta ver el podio.');
        }
        $e['puestos'] = $this->ranking($e);
        $e['ronda']++;
        $e['fase'] = 'tirar';
        $e['jugada'] = [];
        $e['destacada'] = null;
        $e['inicia'] = $ahora;
        $e['termina'] = $ahora + self::TIEMPO_TIRAR;
        $e['pausa'] = null;
        $this->mostrar($e, 'tablero', $ahora);
    }

    public function tirar(array &$e, string $equipo, int $ahora, ?array $dados = null): void
    {
        if ($e['fase'] !== 'tirar') {
            throw new Error('Ahora no se tira.');
        }
        if ($e['pausa'] !== null) {
            throw new Error('La partida está en pausa.');
        }
        $this->mover($e, $equipo, $dados);
        if (count($e['jugada']) === count($e['equipos'])) {
            $this->preguntar($e, $ahora);
        }
    }

    private function mover(array &$e, string $equipo, ?array $dados = null): void
    {
        if (isset($e['jugada'][$equipo])) {
            return; // toque doble
        }
        if ($dados === null) {
            $dados = [];
            for ($i = 0; $i < $e['cfg']['dados']; $i++) {
                $dados[] = random_int(1, 6);
            }
        }
        $n = count($this->tablero['casilleros']);
        $meta = $e['cfg']['vueltas'] * $n;
        $desde = $e['equipos'][$equipo]['pasos'];
        $hasta = min($meta, $desde + array_sum($dados));
        $e['equipos'][$equipo]['pasos'] = $hasta;
        $e['jugada'][$equipo] = [
            'dados' => $dados,
            'desde' => $desde,
            'hasta' => $hasta,
            'casillero' => $hasta % $n,
            'vueltas' => intdiv($hasta, $n) - intdiv($desde, $n),
        ];
        if ($hasta >= $meta) {
            $e['ultima'] = true;
        }
    }

    private function preguntar(array &$e, int $ahora): void
    {
        $orden = array_keys($e['jugada']);
        shuffle($orden);
        foreach ($orden as $eq) {
            $j = &$e['jugada'][$eq];
            $p = $this->elegirPregunta($e, $eq, $j['casillero']);
            $e['usadas'][] = $p['id'];
            $op = array_keys($p['op']);
            if ($p['tipo'] === 'om') {
                shuffle($op);
            }
            $j += ['pregunta' => $p['id'], 'orden' => $op, 'elegida' => null, 'tiempo' => null, 'ok' => null, 'cambio' => 0, 'hechos' => [], 'decision' => null, 'puede' => null];
            unset($j);
        }
        $e['fase'] = 'responder';
        $e['inicia'] = $ahora + self::ESPERA_VIAJE;
        $e['termina'] = $e['inicia'] + $e['cfg']['segundos'] * 1000;
    }

    /** Sin repetir en la partida; más difícil a medida que el equipo suma vueltas. */
    private function elegirPregunta(array $e, string $equipo, int $casillero): array
    {
        $c = $this->tablero['casilleros'][$casillero];
        $lugar = $c['tipo'] === 'lugar' ? $c['lugar'] : $casillero;
        $avance = $e['equipos'][$equipo]['pasos'] / ($e['cfg']['vueltas'] * count($this->tablero['casilleros']));
        $nivel = $avance < 0.25 ? 1 : ($avance < 0.65 ? 2 : 3);
        $usadas = array_count_values($e['usadas']);
        $propias = array_column($e['equipos'][$equipo]['registro'], 'pregunta');
        $mejor = null;
        $puntaje = INF;
        foreach ($this->preguntas as $p) {
            $s = ($usadas[$p['id']] ?? 0) * 100;
            $s += in_array($p['id'], $propias, true) ? 1000 : 0;
            $s += $p['tema'] === $c['tema'] ? 0 : ($p['tema'] === 'General' ? 40 : 10000);
            $s += abs($p['nivel'] - $nivel) * 2;
            if ($p['tema'] === $c['tema']) {
                $s += $p['lugar'] === $lugar ? 0 : ($p['lugar'] === null ? 1 : 2.5);
            }
            $s += random_int(0, 999) / 1000;
            if ($s < $puntaje) {
                [$puntaje, $mejor] = [$s, $p];
            }
        }
        return $mejor;
    }

    public function responder(array &$e, string $equipo, int $opcion, int $ahora): void
    {
        if ($e['fase'] !== 'responder' || !isset($e['jugada'][$equipo])) {
            throw new Error('Se terminó el tiempo de esta pregunta.');
        }
        if ($e['pausa'] !== null) {
            throw new Error('La partida está en pausa.');
        }
        $j = &$e['jugada'][$equipo];
        if ($j['elegida'] !== null) {
            return;
        }
        if ($ahora < $e['inicia']) {
            throw new Error('Todavía no empezó el tiempo.');
        }
        if ($ahora > $e['termina'] + self::MARGEN_RED) {
            throw new Error('Se terminó el tiempo de esta pregunta.');
        }
        if (!in_array($opcion, $j['orden'], true)) {
            throw new Error('Esa opción no existe.');
        }
        $j['elegida'] = $opcion;
        $j['tiempo'] = min($e['cfg']['segundos'], max(1, (int)ceil(($ahora - $e['inicia']) / 1000)));
        unset($j);
        $this->cerrarSiEstan($e);
    }

    private function cerrarSiEstan(array &$e): void
    {
        foreach ($e['jugada'] as $j) {
            if ($j['elegida'] === null) {
                return;
            }
        }
        $this->resolver($e);
    }

    public function cerrarRespuestas(array &$e): void
    {
        if ($e['fase'] !== 'responder') {
            throw new Error('Ahora no hay una pregunta abierta.');
        }
        $this->resolver($e);
    }

    /** Lo que ocurre solo, al vencer un plazo. Devuelve si cambió algo. */
    public function avanzar(array &$e, int $ahora): bool
    {
        $v = $this->vence($e);
        if ($v === null || $ahora < $v) {
            return false;
        }
        if ($e['fase'] === 'tirar') {
            foreach (array_keys($e['equipos']) as $eq) {
                $this->mover($e, $eq);
            }
            $this->preguntar($e, $ahora);
        } else {
            $this->resolver($e);
        }
        return true;
    }

    public function vence(array $e): ?int
    {
        if ($e['pausa'] !== null) {
            return null;
        }
        return match ($e['fase']) {
            'tirar' => $e['termina'],
            'responder' => $e['termina'] + self::MARGEN_RED + 300,
            default => null,
        };
    }

    public function pausar(array &$e, int $ahora): void
    {
        if (!in_array($e['fase'], ['tirar', 'responder'], true)) {
            throw new Error('Solo se puede pausar mientras tiran o responden.');
        }
        if ($e['pausa'] === null) {
            $e['pausa'] = $ahora;
            return;
        }
        $d = $ahora - $e['pausa'];
        $e['inicia'] += $d;
        $e['termina'] += $d;
        $e['pausa'] = null;
    }

    private function resolver(array &$e): void
    {
        $r = $this->tablero['reglas'];
        $seg = $e['cfg']['segundos'];
        $sumar = function (string $eq, int $n, string $texto) use (&$e): void {
            $e['equipos'][$eq]['energia'] += $n;
            $e['jugada'][$eq]['cambio'] += $n;
            $e['jugada'][$eq]['hechos'][] = ['texto' => $texto, 'n' => $n];
        };
        foreach ($e['jugada'] as $eq => $j) {
            $p = $this->preguntas[$j['pregunta']];
            $ok = $j['elegida'] !== null && $j['elegida'] === $p['ok'];
            $e['jugada'][$eq]['ok'] = $ok;
            if ($j['vueltas'] > 0) {
                $sumar($eq, $r['vuelta'] * $j['vueltas'], 'Completó una vuelta al Sol');
            }
            if ($ok) {
                $t = $j['tiempo'] / $seg;
                $rapido = $t <= 1 / 3 ? 3 : ($t <= 5 / 9 ? 2 : ($t <= 7 / 9 ? 1 : 0));
                $sumar($eq, $r['acierto'], 'Acertó');
                if ($rapido) {
                    $sumar($eq, $rapido, 'Respondió rápido');
                }
                if ($this->tablero['casilleros'][$j['casillero']]['tipo'] === 'especial') {
                    $sumar($eq, $r['especial'], 'Casillero especial');
                } elseif (($e['lugares'][$j['casillero']] ?? null) === ['equipo' => $eq, 'etapa' => 3]) {
                    $sumar($eq, $r['baseCompleta'], 'Su base produjo energía');
                }
            }
        }
        // Los pagos van después de los premios, para que alcance la energía recién ganada.
        foreach ($e['jugada'] as $eq => $j) {
            $l = $e['lugares'][$j['casillero']] ?? null;
            if ($l !== null && $l['equipo'] !== $eq) {
                $pago = $this->alquiler($j['casillero'], $l['etapa']);
                $pago = $j['ok'] ? intdiv($pago + 1, 2) : $pago;
                $pago = min($pago, $e['equipos'][$eq]['energia']);
                if ($pago > 0) {
                    $sumar($eq, -$pago, ($j['ok'] ? 'Pagó la mitad a ' : 'Pagó a ') . $this->nombre($l['equipo']));
                    $sumar($l['equipo'], $pago, 'Cobró a ' . $this->nombre($eq));
                }
            }
        }
        foreach (array_keys($e['jugada']) as $eq) {
            if ($e['equipos'][$eq]['energia'] < $r['recargaSi']) {
                $sumar($eq, $r['recarga'], 'Recarga solar');
            }
            $j = $e['jugada'][$eq];
            $e['equipos'][$eq]['registro'][] = [
                'ronda' => $e['ronda'],
                'casillero' => $j['casillero'],
                'pregunta' => $j['pregunta'],
                'elegida' => $j['elegida'],
                'ok' => $j['ok'],
                'tiempo' => $j['tiempo'],
            ];
        }
        foreach ($e['jugada'] as $eq => $j) {
            $e['jugada'][$eq]['puede'] = $j['ok'] ? $this->opcion($e, $eq, $j['casillero']) : null;
        }
        $e['fase'] = 'resultados';
        $e['inicia'] = $e['termina'] = $e['pausa'] = null;
        $this->mostrar($e, 'resultados', 0);
    }

    public function alquiler(int $casillero, int $etapa): int
    {
        $r = $this->tablero['reglas'];
        return (int)round($this->tablero['casilleros'][$casillero]['precio'] * $r['alquiler'] * $r['porEtapa'][$etapa]);
    }

    /** Qué puede hacer un equipo que acertó en ese casillero: ['tipo','costo','etapa'] o null. */
    private function opcion(array $e, string $eq, int $casillero): ?array
    {
        $c = $this->tablero['casilleros'][$casillero];
        if ($c['tipo'] !== 'lugar') {
            return null;
        }
        $l = $e['lugares'][$casillero] ?? null;
        if ($l === null) {
            $op = ['tipo' => 'explorar', 'costo' => $c['precio'], 'etapa' => 0];
        } elseif ($l['equipo'] === $eq && $l['etapa'] < 3) {
            $op = ['tipo' => 'construir', 'costo' => $this->tablero['reglas']['costoEtapa'][$l['etapa'] + 1], 'etapa' => $l['etapa'] + 1];
        } else {
            return null;
        }
        return $e['equipos'][$eq]['energia'] >= $op['costo'] ? $op : null;
    }

    /**
     * La oferta vigente para un equipo. Si dos aciertan en el mismo lugar libre,
     * tiene prioridad el que respondió más rápido.
     */
    public function oferta(array $e, string $eq): ?array
    {
        $j = $e['jugada'][$eq] ?? null;
        if ($e['fase'] !== 'resultados' || $j === null || $j['decision'] !== null || $j['puede'] === null) {
            return null;
        }
        $op = $j['puede'];
        if ($op['tipo'] === 'explorar') {
            $l = $e['lugares'][$j['casillero']] ?? null;
            if ($l !== null) {
                return ['tipo' => 'ocupado', 'por' => $l['equipo']];
            }
            foreach ($e['jugada'] as $otro => $k) {
                if ($otro !== $eq && $k['casillero'] === $j['casillero'] && $k['decision'] === null && $k['puede'] !== null
                    && [$k['tiempo'], $otro] < [$j['tiempo'], $eq]) {
                    return ['tipo' => 'esperar', 'por' => $otro];
                }
            }
        }
        return $op;
    }

    public function decidir(array &$e, string $eq, bool $si): void
    {
        $op = $this->oferta($e, $eq);
        if ($op === null) {
            throw new Error('Ya no hay nada para decidir en esta ronda.');
        }
        if (!$si) {
            $e['jugada'][$eq]['decision'] = 'no';
            return;
        }
        if (!isset($op['costo'])) {
            throw new Error($op['tipo'] === 'ocupado' ? 'Otro equipo ya exploró este lugar.' : 'Primero decide el equipo que respondió más rápido.');
        }
        $c = $e['jugada'][$eq]['casillero'];
        $e['equipos'][$eq]['energia'] -= $op['costo'];
        $e['equipos'][$eq]['invertida'] += $op['costo'];
        $e['lugares'][$c] = ['equipo' => $eq, 'etapa' => $op['etapa']];
        $e['jugada'][$eq]['decision'] = 'si';
        $etapa = ['', 'una sonda', 'un robot', 'una base'][$op['etapa']];
        $e['jugada'][$eq]['hechos'][] = ['texto' => $op['etapa'] === 0 ? 'Exploró ' . $this->tablero['casilleros'][$c]['nombre'] : "Construyó $etapa", 'n' => null];
    }

    public function terminar(array &$e): void
    {
        if ($e['ronda'] === 0) {
            throw new Error('La partida todavía no empezó.');
        }
        $e['fase'] = 'fin';
        $e['inicia'] = $e['termina'] = $e['pausa'] = null;
        $this->mostrar($e, 'podio', 0);
    }

    // ---------------------------------------------------------------- pantallas

    public function mostrar(array &$e, string $pantalla, int $ahora): void
    {
        if (!in_array($pantalla, ['portada', 'video', 'tablero', 'resultados', 'pregunta', 'podio', 'repaso'], true)) {
            throw new Error('Esa pantalla no existe.');
        }
        $e['pantalla'] = $pantalla;
        $e['pantallaEn'] = $ahora;
    }

    public function destacar(array &$e, string $equipo): void
    {
        if ($e['fase'] !== 'resultados' || !isset($e['jugada'][$equipo])) {
            throw new Error('Las preguntas se pueden comentar cuando termina la ronda.');
        }
        $e['destacada'] = $e['jugada'][$equipo]['pregunta'];
        $this->mostrar($e, 'pregunta', 0);
    }

    public function nombre(string $equipo): string
    {
        return $this->tablero['equipos'][$equipo]['nombre'];
    }

    public static function resumen(array $equipo): array
    {
        $ok = count(array_filter($equipo['registro'], static fn ($r) => $r['ok']));
        $t = array_filter(array_column($equipo['registro'], 'tiempo'), static fn ($x) => $x !== null);
        return [
            'aciertos' => $ok,
            'preguntas' => count($equipo['registro']),
            'medio' => $t ? (int)round(array_sum($t) / count($t)) : null,
            'total' => $equipo['energia'] + $equipo['invertida'],
        ];
    }

    /** Códigos de equipo, del primero al último. La energía invertida también cuenta. */
    public function ranking(array $e): array
    {
        $s = array_map(self::resumen(...), $e['equipos']);
        $ids = array_keys($s);
        usort($ids, static fn ($a, $b) => [$s[$b]['total'], $s[$b]['aciertos'], $s[$a]['medio'] ?? 999, $a]
            <=> [$s[$a]['total'], $s[$a]['aciertos'], $s[$b]['medio'] ?? 999, $b]);
        return $ids;
    }

    /** Preguntas más falladas de la partida, para el repaso final. */
    public function falladas(array $e, int $max = 6): array
    {
        $n = [];
        foreach ($e['equipos'] as $eq) {
            foreach ($eq['registro'] as $r) {
                if (!$r['ok']) {
                    $n[$r['pregunta']] = ($n[$r['pregunta']] ?? 0) + 1;
                }
            }
        }
        $temas = [];
        foreach ($n as $id => $k) {
            $temas[$this->preguntas[$id]['tema']] = ($temas[$this->preguntas[$id]['tema']] ?? 0) + $k;
        }
        $ids = array_map('strval', array_keys($n));
        usort($ids, fn ($a, $b) => [$n[$b], $temas[$this->preguntas[$b]['tema']], $a] <=> [$n[$a], $temas[$this->preguntas[$a]['tema']], $b]);
        return array_map($this->conRespuesta(...), array_slice($ids, 0, $max));
    }

    private function conRespuesta(string $id): array
    {
        $p = $this->preguntas[$id];
        return ['tema' => $p['tema'], 'texto' => $p['texto'], 'correcta' => $p['op'][$p['ok']], 'explica' => $p['explica']];
    }

    /**
     * Lo que puede ver cada pantalla. $rol: 'docente', 'proyector' o el código de un equipo.
     * Los nombres de los integrantes solo van al docente y a su propio equipo, y nadie recibe
     * las respuestas antes de que cierre la ronda.
     */
    public function vista(array $e, string $rol): array
    {
        $abierta = in_array($e['fase'], ['tirar', 'responder'], true);
        $equipos = [];
        foreach ($e['equipos'] as $id => $q) {
            $equipos[$id] = ['pasos' => $q['pasos'], 'energia' => $q['energia'], 'liberado' => $q['liberado']] + self::resumen($q)
                + ['lugares' => count(array_filter($e['lugares'], static fn ($l) => $l['equipo'] === $id))];
            if ($rol === 'docente' || $rol === $id) {
                $equipos[$id]['integrantes'] = $q['integrantes'];
            }
        }
        $jugada = [];
        foreach ($e['jugada'] as $id => $j) {
            $v = array_intersect_key($j, array_flip(['dados', 'desde', 'hasta', 'casillero', 'vueltas']));
            if (isset($j['pregunta'])) {
                $v['respondio'] = $j['elegida'] !== null;
                $p = $this->preguntas[$j['pregunta']];
                if ($rol === $id) {
                    $v['pregunta'] = ['texto' => $p['texto'], 'tipo' => $p['tipo'], 'opciones' => array_map(static fn ($o) => ['id' => $o, 'texto' => $p['op'][$o]], $j['orden'])];
                    $v['elegida'] = $j['elegida'];
                }
                if (!$abierta) {
                    $v += ['ok' => $j['ok'], 'tiempo' => $j['tiempo'], 'cambio' => $j['cambio'], 'hechos' => $j['hechos'], 'decision' => $j['decision']];
                    if ($rol === $id || $rol === 'docente') {
                        $v['solucion'] = $this->conRespuesta($p['id']);
                        $v['oferta'] = $this->oferta($e, $id);
                        $v['dijo'] = $j['elegida'] === null ? null : $p['op'][$j['elegida']];
                    }
                }
            }
            $jugada[$id] = $v;
        }
        $out = array_intersect_key($e, array_flip(['codigo', 'fase', 'cfg', 'ronda', 'puestos', 'inicia', 'termina', 'pausa', 'ultima', 'pantalla', 'pantallaEn']));
        $out += [
            'equipos' => (object)$equipos,
            'jugada' => (object)$jugada,
            'lugares' => (object)$e['lugares'],
            'ranking' => $this->ranking($e),
            'destacada' => $e['destacada'] !== null && !$abierta ? $this->conRespuesta($e['destacada']) : null,
        ];
        if (isset($e['previstos'])) {
            // Los teléfonos eligen por equipo y tema; los nombres previstos solo los ve el docente.
            $out['previstos'] = (object)array_map(static fn ($g) => $rol === 'docente' ? $g : ['tema' => $g['tema']], $e['previstos']);
            if ($rol === 'docente') {
                $out['clase'] = $e['clase'];
            }
        }
        if ($e['fase'] === 'fin' && ($rol === 'docente' || $rol === 'proyector')) {
            $out['falladas'] = $this->falladas($e);
        }
        return $out;
    }
}
