<?php
declare(strict_types=1);

namespace Exploradores;

/**
 * Reglas de una clase: grupos, estudiantes y calificaciones del 1 al 10.
 * Cada grupo es uno de los equipos del juego. Una nota final aparece solo cuando están todas sus partes.
 */
final class Clase
{
    public const CRITERIOS = [
        'individual' => ['nombre' => 'Nota individual del oral', 'criterios' => ['dominio' => 'Dominio del tema', 'claridad' => 'Claridad al exponer', 'participacion' => 'Participación equitativa', 'respuestas' => 'Respuesta a preguntas']],
        'canva' => ['nombre' => 'Presentación en Canva', 'criterios' => ['contenido' => 'Contenido', 'diseno' => 'Diseño']],
        'grupo' => ['nombre' => 'Trabajo del grupo', 'criterios' => ['orden' => 'Orden y coordinación', 'tiempo' => 'Uso del tiempo']],
        'juego' => ['nombre' => 'Energía en el juego', 'criterios' => []],
        'prueba' => ['nombre' => 'Prueba escrita', 'criterios' => []],
    ];
    public const PESOS = ['individual' => 40, 'canva' => 20, 'grupo' => 15, 'juego' => 15, 'prueba' => 10];
    /** Criterios que pueden quedar en blanco: se promedian los demás. */
    public const OPCIONALES = ['respuestas'];
    public const MAX_ESTUDIANTES = 8;

    public static function nueva(string $nombre): array
    {
        return ['nombre' => self::nombre($nombre), 'pesos' => self::PESOS, 'armado' => 0, 'grupos' => []];
    }

    public static function limpiar(mixed $s, int $max): string
    {
        return is_string($s) ? mb_substr(trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $s)), 0, $max) : '';
    }

    public static function nombre(mixed $s): string
    {
        $s = self::limpiar($s, 60);
        if ($s === '') {
            throw new Error('Escribí el nombre de la clase, por ejemplo 1º 3.');
        }
        return $s;
    }

    /**
     * Guarda la lista completa de grupos. Las notas se conservan por estudiante y por grupo.
     * $armado evita que una página vieja borre estudiantes que se agregaron desde otro dispositivo.
     *
     * @param array<string,array{tema?:string,estudiantes?:array<array{id?:string,nombre?:string}>}> $nuevos
     * @param string[] $equipos
     */
    public static function armar(array &$c, array $nuevos, int $armado, array $equipos): void
    {
        if ($armado !== $c['armado']) {
            throw new Error('Los grupos se cambiaron desde otro dispositivo. Volvé a abrir la clase.');
        }
        $out = [];
        foreach ($equipos as $eq) {
            $g = $nuevos[$eq] ?? null;
            $antes = $c['grupos'][$eq] ?? null;
            $est = [];
            foreach (is_array($g) && is_array($g['estudiantes'] ?? null) ? $g['estudiantes'] : [] as $s) {
                $nombre = self::limpiar(is_array($s) ? $s['nombre'] ?? '' : '', 60);
                if ($nombre === '') {
                    continue;
                }
                $id = is_string($s['id'] ?? null) && isset($antes['estudiantes'][$s['id']]) && !isset($est[$s['id']]) ? $s['id'] : 'e' . bin2hex(random_bytes(5));
                $est[$id] = ['nombre' => $nombre, 'notas' => $antes['estudiantes'][$id]['notas'] ?? [], 'pruebas' => $antes['estudiantes'][$id]['pruebas'] ?? [],
                    'ausente' => $antes['estudiantes'][$id]['ausente'] ?? false, 'sinPrueba' => $antes['estudiantes'][$id]['sinPrueba'] ?? false];
            }
            if (count($est) > self::MAX_ESTUDIANTES) {
                throw new Error('Pueden ser hasta ' . self::MAX_ESTUDIANTES . ' estudiantes por grupo.');
            }
            if ($est) {
                $out[$eq] = [
                    'tema' => self::limpiar($g['tema'] ?? '', 60),
                    'estudiantes' => $est,
                    'notas' => $antes['notas'] ?? [],
                    'obs' => $antes['obs'] ?? '',
                    'juego' => $antes['juego'] ?? null,
                    'corregida' => $antes['corregida'] ?? null,
                ];
            }
        }
        $c['grupos'] = $out;
        $c['armado']++;
    }

    /**
     * Los pesos de una clase. Las que seguían con los pesos de fábrica de antes (la prueba escrita no contaba)
     * pasan a los nuevos; si el docente los había cambiado, se respetan.
     *
     * @return array<string,int>
     */
    public static function pesosDe(array $c): array
    {
        $p = $c['pesos'] + ['prueba' => 0];
        // Entre las versiones 1.12 y 1.13 hubo una nota individual directa: su peso vuelve a la individual.
        $p['individual'] += $p['directa'] ?? 0;
        unset($p['directa']);
        if (empty($c['pesosElegidos']) && $p == ['individual' => 50, 'canva' => 20, 'grupo' => 15, 'juego' => 15, 'prueba' => 0]) {
            return self::PESOS;
        }
        return array_replace(self::PESOS, $p);
    }

    public static function pesos(array &$c, array $pesos): void
    {
        $p = [];
        foreach (array_keys(self::PESOS) as $k) {
            $v = $pesos[$k] ?? ($k === 'prueba' ? 0 : null);
            if (!is_int($v) || $v < 0 || $v > 100) {
                throw new Error('Los pesos tienen que ser números enteros entre 0 y 100.');
            }
            $p[$k] = $v;
        }
        if (array_sum($p) !== 100) {
            throw new Error('Los pesos tienen que sumar 100. Ahora suman ' . array_sum($p) . '.');
        }
        $c['pesos'] = $p;
        $c['pesosElegidos'] = true;
    }

    private static function grupo(array $c, string $eq): void
    {
        if (!isset($c['grupos'][$eq])) {
            throw new Error('Ese grupo ya no está en la clase.');
        }
    }

    /** Pone o borra (null) una nota. Con $estudiante es individual; sin él, del grupo. */
    public static function calificar(array &$c, string $eq, string $estudiante, string $criterio, mixed $nota): void
    {
        self::grupo($c, $eq);
        if ($nota !== null && (!is_int($nota) || $nota < 1 || $nota > 10)) {
            throw new Error('La nota tiene que ser del 1 al 10.');
        }
        $g = &$c['grupos'][$eq];
        if ($estudiante !== '') {
            if (!isset($g['estudiantes'][$estudiante])) {
                throw new Error('Ese estudiante ya no está en el grupo.');
            }
            $validos = self::CRITERIOS['individual']['criterios'];
            $notas = &$g['estudiantes'][$estudiante]['notas'];
        } else {
            $validos = self::CRITERIOS['canva']['criterios'] + self::CRITERIOS['grupo']['criterios'];
            $notas = &$g['notas'];
        }
        if (!isset($validos[$criterio])) {
            throw new Error('Ese criterio no existe.');
        }
        if ($nota === null) {
            unset($notas[$criterio]);
        } else {
            $notas[$criterio] = $nota;
        }
    }

    /**
     * Quien no asistió a la presentación hace una prueba escrita más larga, y esa nota vale por la individual
     * y por la de la prueba. Si tampoco la hace ($sinPrueba), las dos valen 1. Las notas de los criterios no se borran, por si se marcó por error.
     */
    public static function asistencia(array &$c, string $eq, string $estudiante, bool $ausente, bool $sinPrueba): void
    {
        self::grupo($c, $eq);
        if (!isset($c['grupos'][$eq]['estudiantes'][$estudiante])) {
            throw new Error('Ese estudiante ya no está en el grupo.');
        }
        $c['grupos'][$eq]['estudiantes'][$estudiante]['ausente'] = $ausente;
        $c['grupos'][$eq]['estudiantes'][$estudiante]['sinPrueba'] = $ausente && $sinPrueba;
    }

    public static function observar(array &$c, string $eq, string $texto): void
    {
        self::grupo($c, $eq);
        $c['grupos'][$eq]['obs'] = mb_substr(trim((string)preg_replace('/[^\P{C}\n]+/u', '', $texto)), 0, 1000);
    }

    /** Corrige a mano la nota del juego; con null vuelve a valer la que sale de la energía. */
    public static function corregir(array &$c, string $eq, mixed $nota): void
    {
        self::grupo($c, $eq);
        if ($nota !== null) {
            if ((!is_int($nota) && !is_float($nota)) || $nota < 1 || $nota > 10) {
                throw new Error('La nota tiene que ser del 1 al 10.');
            }
            $nota = round((float)$nota, 1);
        }
        $c['grupos'][$eq]['corregida'] = $nota;
    }

    /**
     * Copia el resultado de una partida terminada. Queda en la clase aunque después se borre la partida.
     *
     * @param array<string,int> $energias
     */
    public static function recibirJuego(array &$c, string $codigo, array $energias, string $fecha): void
    {
        $maximo = $energias ? max($energias) : 0;
        foreach ($energias as $eq => $n) {
            if (isset($c['grupos'][$eq])) {
                $c['grupos'][$eq]['juego'] = ['partida' => $codigo, 'fecha' => $fecha, 'energia' => $n, 'maximo' => $maximo];
            }
        }
    }

    /** Copia la nota de una prueba individual; con null la saca. Devuelve false si el estudiante ya no está en la clase. */
    public static function recibirPrueba(array &$c, int $prueba, string $estudiante, ?float $nota): bool
    {
        foreach ($c['grupos'] as &$g) {
            if (isset($g['estudiantes'][$estudiante])) {
                if ($nota === null) {
                    unset($g['estudiantes'][$estudiante]['pruebas'][$prueba]);
                } else {
                    $g['estudiantes'][$estudiante]['pruebas'][$prueba] = $nota;
                }
                return true;
            }
        }
        return false;
    }

    /** El equipo con más energía recibe 10 y los demás, en proporción; el mínimo es 1. */
    public static function notaEnergia(?array $juego): ?float
    {
        if ($juego === null) {
            return null;
        }
        return $juego['maximo'] > 0 ? max(1.0, round(10 * $juego['energia'] / $juego['maximo'], 1)) : 1.0;
    }

    /** Promedio de los criterios de un bloque, o null si falta alguno que no sea opcional. */
    private static function promedio(string $bloque, array $notas): ?float
    {
        $n = array_intersect_key($notas, self::CRITERIOS[$bloque]['criterios']);
        $faltan = array_diff(array_keys(array_diff_key(self::CRITERIOS[$bloque]['criterios'], $n)), self::OPCIONALES);
        return $faltan ? null : array_sum($n) / count($n);
    }

    private static function redondear(?float $n): ?float
    {
        return $n === null ? null : round(round($n, 6), 1);
    }

    /** Todo lo que muestra la página, con los promedios y las notas finales ya calculados. */
    public static function vista(array $c): array
    {
        $grupos = [];
        $c['pesos'] = self::pesosDe($c);
        foreach ($c['grupos'] as $eq => $g) {
            $comun = [
                'canva' => self::promedio('canva', $g['notas']),
                'grupo' => self::promedio('grupo', $g['notas']),
                'juego' => $g['corregida'] ?? self::notaEnergia($g['juego']),
            ];
            $est = [];
            foreach ($g['estudiantes'] as $id => $s) {
                $pruebas = $s['pruebas'] ?? [];
                $prueba = $pruebas ? array_sum($pruebas) / count($pruebas) : null;
                $ausente = $s['ausente'] ?? false;
                $sinPrueba = $ausente && $prueba === null && ($s['sinPrueba'] ?? false);
                $prueba ??= $sinPrueba ? 1.0 : null;
                $partes = ['individual' => $ausente ? $prueba : self::promedio('individual', $s['notas']), 'prueba' => $prueba] + $comun;
                $final = 0.0;
                $falta = [];
                foreach ($c['pesos'] as $k => $peso) {
                    if ($peso > 0 && $partes[$k] === null) {
                        $falta[] = $ausente && $k === 'individual' ? 'prueba' : $k;
                    }
                    $final += $peso * ($partes[$k] ?? 0) / 100;
                }
                $est[] = ['id' => $id, 'nombre' => $s['nombre'], 'notas' => (object)array_intersect_key($s['notas'], self::CRITERIOS['individual']['criterios']),
                    'ausente' => $ausente, 'sinPrueba' => $sinPrueba, 'individual' => self::redondear($partes['individual']), 'prueba' => self::redondear($partes['prueba']),
                    'final' => $falta ? null : self::redondear($final), 'falta' => array_values(array_unique($falta))];
            }
            $grupos[$eq] = ['tema' => $g['tema'], 'estudiantes' => $est, 'notas' => (object)$g['notas'], 'obs' => $g['obs'], 'juego' => $g['juego'],
                'energiaNota' => self::notaEnergia($g['juego']), 'corregida' => $g['corregida'], 'partes' => array_map(self::redondear(...), $comun)];
        }
        return ['nombre' => $c['nombre'], 'pesos' => $c['pesos'], 'armado' => $c['armado'], 'grupos' => (object)$grupos];
    }

    /** Lo que necesita una partida: por equipo, el tema y los nombres. */
    public static function previstos(array $c): array
    {
        return array_map(static fn ($g) => ['tema' => $g['tema'], 'integrantes' => array_column(array_values($g['estudiantes']), 'nombre')], $c['grupos']);
    }
}
