<?php
declare(strict_types=1);

namespace Exploradores;

require_once __DIR__ . '/Hoja.php';
require_once __DIR__ . '/Clase.php';

/** Rúbrica del docente: cinco niveles por criterio, en dos hojas apaisadas. */
final class Rubrica extends Hoja
{
    private const ANCHO_CRITERIO = 32;
    private const ANCHO_NIVEL = 47;

    public static function leer(string $raiz): array
    {
        return json_decode((string)file_get_contents("$raiz/data/exploradores/rubrica.json"), true, 8, JSON_THROW_ON_ERROR);
    }

    public function __construct(private array $rubrica)
    {
        parent::__construct('Rúbrica de la presentación oral', 'L');
    }

    public function Footer(): void
    {
        $this->pie('Rúbrica para el docente');
    }

    /** @param array<string,int> $pesos */
    public function crear(array $pesos): self
    {
        $this->AddPage();
        $this->titulo('Rúbrica de la presentación oral');
        $this->nota('Cada nivel abarca dos notas: la más alta si cumple todo lo que dice, la más baja si cumple solo una parte. Las notas de un mismo bloque se promedian.');
        $this->bloque('individual', $pesos, 'promedio de los criterios de cada estudiante');
        $this->Ln(2);
        $this->nota('Si a un estudiante no se le hace ninguna pregunta, ese criterio queda en blanco y se promedian los otros tres. Quien no asiste a la presentación hace una prueba escrita de 36 preguntas, y esa nota vale por la nota individual y por la prueba; si no la hace, las dos valen 1. Las notas del grupo son las mismas para todos.');
        if ($pesos['prueba'] > 0) {
            $this->nota("Prueba escrita: {$pesos['prueba']} %. Su nota sale sola al corregir la hoja.");
        }
        $this->AddPage();
        $this->bloque('canva', $pesos, 'nota del grupo');
        $this->bloque('grupo', $pesos, 'nota del grupo');
        $this->bloque('juego', $pesos, 'nota del grupo, se calcula sola');
        return $this;
    }

    private function bloque(string $bloque, array $pesos, string $quien): void
    {
        $b = Clase::CRITERIOS[$bloque];
        $this->sub("{$b['nombre']}: {$pesos[$bloque]} %, $quien");
        $encabezado = ['Criterio'];
        foreach ($this->rubrica['niveles'] as $i => $n) {
            // La nota del juego lleva decimales: cada tramo llega hasta donde empieza el siguiente.
            $hasta = $bloque === 'juego' && $n['notas'][1] < 10 ? "{$n['notas'][1]},9" : $n['notas'][1];
            $encabezado[] = "{$n['notas'][0]} a $hasta: {$n['nombre']}";
        }
        $this->renglon($encabezado, true);
        foreach ($b['criterios'] ?: ['juego' => 'Energía al terminar'] as $k => $nombre) {
            $this->renglon([$nombre, ...$this->rubrica['criterios'][$k]], false);
        }
    }

    private function renglon(array $textos, bool $encabezado): void
    {
        $partes = [];
        foreach ($textos as $i => $t) {
            $this->letra($encabezado || $i === 0 ? 'B' : '', 9.5);
            $partes[] = $this->renglones($t, ($i ? self::ANCHO_NIVEL : self::ANCHO_CRITERIO) - 2);
        }
        $alto = max(array_map('count', $partes)) * 4.4 + 4;
        $x = 15.0;
        $y = $this->GetY();
        $this->SetDrawColor(...self::LINEA);
        $this->SetFillColor(...($encabezado ? self::TINTA : [255, 255, 255]));
        foreach ($partes as $i => $r) {
            $w = $i ? self::ANCHO_NIVEL : self::ANCHO_CRITERIO;
            $this->Rect($x, $y, $w, $alto, 'FD');
            $this->letra($encabezado || $i === 0 ? 'B' : '', 9.5, $encabezado ? [255, 255, 255] : self::TINTA);
            foreach ($r as $k => $linea) {
                $this->SetXY($x + 1, $y + 2 + $k * 4.4);
                $this->Cell($w - 2, 4.4, $linea);
            }
            $x += $w;
        }
        $this->SetXY(15, $y + $alto);
    }
}
