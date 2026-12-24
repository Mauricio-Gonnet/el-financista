<?php
declare(strict_types=1);

namespace Exploradores;

require_once __DIR__ . '/Hoja.php';

/** PDF para la evaluación: resumen de la clase y una hoja por equipo. */
final class Informe extends Hoja
{
    public function __construct(private Juego $juego, private array $e, private string $fecha)
    {
        parent::__construct('Exploradores del Sistema Solar');
    }

    public function Footer(): void
    {
        $this->pie("Partida {$this->e['codigo']}");
    }

    private static function pct(array $r): string
    {
        return $r['preguntas'] ? round($r['aciertos'] / $r['preguntas'] * 100) . ' %' : '-';
    }

    private static function seg(?int $s): string
    {
        return $s === null ? '-' : "$s s";
    }

    public function clase(): void
    {
        $this->AddPage();
        $this->titulo('Resultados de la clase');
        $this->nota("Exploradores del Sistema Solar · {$this->fecha} · Partida {$this->e['codigo']} · {$this->e['ronda']} rondas");
        $this->sub('Todos los equipos');
        $this->fila([[14, 'Puesto', 'L', 'B'], [26, 'Equipo', 'L', 'B'], [70, 'Integrantes', 'L', 'B'], [20, 'Aciertos', 'R', 'B'], [14, '%', 'R', 'B'], [18, 'Tiempo', 'R', 'B'], [18, 'Energía', 'R', 'B']]);
        foreach ($this->juego->ranking($this->e) as $i => $id) {
            $q = $this->e['equipos'][$id];
            $r = Juego::resumen($q);
            $this->fila([[14, (string)($i + 1)], [26, $this->juego->nombre($id), 'L', 'B'], [70, implode(', ', $q['integrantes'])],
                [20, "{$r['aciertos']} de {$r['preguntas']}", 'R'], [14, self::pct($r), 'R'], [18, self::seg($r['medio']), 'R'], [18, (string)$r['total'], 'R']]);
        }
        $this->Ln(3);
        $this->nota('El puesto se define por la energía. Para evaluar conocimientos conviene mirar los aciertos, porque la energía también depende del dado y de las decisiones del juego. El tiempo es el promedio de respuesta.');
        $f = $this->juego->falladas($this->e, 8);
        if ($f) {
            $this->sub('Preguntas para repasar con la clase');
            foreach ($f as $p) {
                $this->fila([[24, $p['tema'], 'L', 'B'], [90, $p['texto']], [66, $p['correcta']]]);
            }
        }
    }

    public function equipo(string $id): void
    {
        $q = $this->e['equipos'][$id];
        $r = Juego::resumen($q);
        $puesto = array_search($id, $this->juego->ranking($this->e), true) + 1;
        $this->AddPage();
        $this->titulo('Equipo ' . $this->juego->nombre($id));
        $this->letra('', 10);
        $this->MultiCell(0, 5, self::t('Integrantes: ' . implode(', ', $q['integrantes'])));
        $this->nota("{$this->fecha} · Partida {$this->e['codigo']}");
        $this->Ln(3);
        $y = $this->GetY();
        $this->SetDrawColor(...self::TINTA);
        foreach ([['Aciertos', "{$r['aciertos']} de {$r['preguntas']}"], ['Porcentaje', self::pct($r)], ['Tiempo medio', self::seg($r['medio'])], ['Energía', (string)$r['total']], ['Puesto', "$puesto de " . count($this->e['equipos'])]] as $i => [$k, $v]) {
            $x = 15 + $i * 36.5;
            $this->Rect($x, $y, 34, 14);
            $this->letra('', 8, self::GRIS);
            $this->SetXY($x + 1, $y + 1.5);
            $this->Cell(32, 4, self::t($k));
            $this->letra('B', 13);
            $this->SetXY($x + 1, $y + 6);
            $this->Cell(32, 6, self::t($v));
        }
        $this->SetXY(15, $y + 18);
        $this->fila([[13, 'Ronda', 'L', 'B'], [34, 'Lugar', 'L', 'B'], [101, 'Pregunta', 'L', 'B'], [18, 'Resultado', 'L', 'B'], [14, 'Tiempo', 'R', 'B']], 8.5, 3.8);
        foreach ($q['registro'] as $g) {
            $p = $this->juego->pregunta($g['pregunta']);
            $this->fila([[13, (string)$g['ronda']], [34, $this->juego->tablero['casilleros'][$g['casillero']]['nombre']], [101, $p['texto'] ?? ''],
                [18, $g['ok'] ? 'Bien' : ($g['elegida'] === null ? 'Sin resp.' : 'Mal'), 'L', $g['ok'] ? '' : 'B'], [14, self::seg($g['tiempo']), 'R']], 8.5, 3.8);
        }
        $mal = [];
        foreach ($q['registro'] as $g) {
            $p = $this->juego->pregunta($g['pregunta']);
            if (!$g['ok'] && $p) {
                $mal[$p['tema'] === 'General' ? 'Sistema Solar en general' : $p['tema']] = true;
            }
        }
        if ($mal) {
            $this->sub('Temas para repasar');
            $this->letra('', 10);
            $this->MultiCell(0, 5, self::t(implode(', ', array_keys($mal)) . '.'));
        }
        if ($this->GetY() > $this->PageBreakTrigger - 22) {
            $this->AddPage();
        }
        $this->Ln(6);
        $y = $this->GetY() + 5;
        $this->letra('B', 10);
        $this->SetDrawColor(...self::TINTA);
        $this->Text(15, $y, self::t('Calificación:'));
        $this->Line(39, $y + 0.5, 65, $y + 0.5);
        $this->Text(72, $y, 'Observaciones:');
        $this->Line(101, $y + 0.5, 195, $y + 0.5);
        $this->Line(15, $y + 9, 195, $y + 9);
    }
}
