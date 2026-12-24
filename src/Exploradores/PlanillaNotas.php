<?php
declare(strict_types=1);

namespace Exploradores;

require_once __DIR__ . '/Hoja.php';

/** Notas de una clase, en PDF para guardar o imprimir y en CSV para una planilla de cálculo. */
final class PlanillaNotas extends Hoja
{
    private array $v;

    public function __construct(private Juego $juego, array $clase, private string $fecha)
    {
        parent::__construct('Notas de ' . $clase['nombre']);
        $this->v = Clase::vista($clase);
    }

    public function Footer(): void
    {
        $this->pie($this->v['nombre']);
    }

    private static function n(int|float|null $n): string
    {
        return $n === null ? '-' : str_replace('.', ',', (string)round($n, 1));
    }

    public function crear(): self
    {
        $v = $this->v;
        $this->AddPage();
        $this->titulo('Notas de ' . $v['nombre']);
        $pesos = [];
        foreach ($v['pesos'] as $k => $p) {
            if ($p === 0) {
                continue;
            }
            $pesos[] = Clase::CRITERIOS[$k]['nombre'] . " $p %";
        }
        $this->nota("Exploradores del Sistema Solar · {$this->fecha} · Notas del 1 al 10. " . implode(', ', $pesos) . '.');
        foreach ((array)$v['grupos'] as $eq => $g) {
            if ($this->GetY() > $this->PageBreakTrigger - 45) {
                $this->AddPage();
            }
            $this->sub($this->juego->nombre($eq) . ($g['tema'] !== '' ? ": {$g['tema']}" : ''));
            $this->fila([[48, 'Estudiante', 'L', 'B'], [14, 'Dominio', 'R', 'B'], [14, 'Claridad', 'R', 'B'], [15, 'Particip.', 'R', 'B'], [12, 'Resp.', 'R', 'B'], [18, 'Individual', 'R', 'B'], [12, 'Canva', 'R', 'B'], [12, 'Grupo', 'R', 'B'], [11, 'Juego', 'R', 'B'], [14, 'Prueba', 'R', 'B'], [10, 'Final', 'R', 'B']], 8.5);
            foreach ($g['estudiantes'] as $s) {
                $t = $s['ausente'] ? [] : (array)$s['notas'];
                $this->fila([[48, $s['nombre'] . ($s['ausente'] ? ' (no asistió)' : '')], [14, self::n($t['dominio'] ?? null), 'R'], [14, self::n($t['claridad'] ?? null), 'R'], [15, self::n($t['participacion'] ?? null), 'R'], [12, self::n($t['respuestas'] ?? null), 'R'],
                    [18, self::n($s['individual']), 'R'], [12, self::n($g['partes']['canva']), 'R'], [12, self::n($g['partes']['grupo']), 'R'], [11, self::n($g['partes']['juego']), 'R'], [14, self::n($s['prueba']), 'R'], [10, self::n($s['final']), 'R', 'B']]);
            }
            if ($g['obs'] !== '') {
                $this->nota('Observaciones: ' . $g['obs']);
            }
        }
        return $this;
    }

    public static function csv(Juego $juego, array $clase): string
    {
        $v = Clase::vista($clase);
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['Equipo', 'Tema', 'Estudiante', 'Asistencia', 'Dominio del tema', 'Claridad al exponer', 'Participación equitativa', 'Respuesta a preguntas', 'Nota individual', 'Canva', 'Trabajo del grupo', 'Juego', 'Prueba individual', 'Nota final'], ';', '"', '');
        // Un texto que empieza como fórmula no se debe ejecutar al abrir la planilla.
        $txt = static fn (string $s): string => preg_match('/^[=+\-@]/', $s) ? "'$s" : $s;
        $num = static fn (int|float|null $n): string => $n === null ? '' : self::n($n);
        foreach ((array)$v['grupos'] as $eq => $g) {
            foreach ($g['estudiantes'] as $s) {
                $t = $s['ausente'] ? [] : (array)$s['notas'];
                fputcsv($f, [$juego->nombre($eq), $txt($g['tema']), $txt($s['nombre']), $s['ausente'] ? 'No asistió' : '', $num($t['dominio'] ?? null), $num($t['claridad'] ?? null), $num($t['participacion'] ?? null), $num($t['respuestas'] ?? null),
                    $num($s['individual']), $num($g['partes']['canva']), $num($g['partes']['grupo']), $num($g['partes']['juego']), $num($s['prueba']), $num($s['final'])], ';', '"', '');
            }
        }
        rewind($f);
        return "\u{FEFF}" . stream_get_contents($f);
    }
}
