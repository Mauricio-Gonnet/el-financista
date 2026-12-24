<?php
declare(strict_types=1);

namespace Exploradores;

require_once __DIR__ . '/fpdf/fpdf.php';

/** Lo común a los PDF del juego: hoja A4, letras, tablas y pie de página. */
abstract class Hoja extends \FPDF
{
    protected const TINTA = [19, 26, 58];
    protected const GRIS = [75, 85, 120];
    protected const LINEA = [184, 194, 216];

    public function __construct(string $titulo, string $orientacion = 'P')
    {
        parent::__construct($orientacion, 'mm', 'A4');
        $this->SetMargins(15, 14, 15);
        $this->SetAutoPageBreak(true, 16);
        $this->SetTitle($titulo, true);
        $this->AliasNbPages();
    }

    protected function pie(string $texto): void
    {
        $this->SetY(-12);
        $this->letra('', 8, self::GRIS);
        $this->Cell(0, 5, self::t("Exploradores del Sistema Solar · $texto · Página ") . $this->PageNo() . ' de {nb}', 0, 0, 'C');
    }

    /** Las fuentes del PDF usan Windows-1252. */
    protected static function t(string $s): string
    {
        $r = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', strtr($s, ['−' => '-']));
        return $r === false ? mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : $r;
    }

    protected function letra(string $estilo, float $tam, array $color = self::TINTA): void
    {
        $this->SetFont('Helvetica', $estilo, $tam);
        $this->SetTextColor(...$color);
    }

    /** Parte un texto en renglones que entren en $ancho. */
    protected function renglones(string $texto, float $ancho): array
    {
        $out = [];
        $r = '';
        foreach (explode(' ', self::t($texto)) as $p) {
            while ($this->GetStringWidth($p) > $ancho - 2) {
                $k = strlen($p) - 1;
                while ($k > 1 && $this->GetStringWidth(substr($p, 0, $k)) > $ancho - 2) {
                    $k--;
                }
                if ($r !== '') {
                    $out[] = $r;
                    $r = '';
                }
                $out[] = substr($p, 0, $k);
                $p = substr($p, $k);
            }
            $prueba = $r === '' ? $p : "$r $p";
            if ($this->GetStringWidth($prueba) > $ancho - 2) {
                $out[] = $r;
                $r = $p;
            } else {
                $r = $prueba;
            }
        }
        $out[] = $r;
        return $out;
    }

    /** @param array<array{0:float,1:string,2?:string,3?:string}> $celdas ancho, texto, alineación, estilo */
    protected function fila(array $celdas, float $tam = 9, float $alto = 4.2): void
    {
        $partes = [];
        $max = 1;
        foreach ($celdas as $c) {
            $this->letra($c[3] ?? '', $tam);
            $partes[] = $this->renglones($c[1], $c[0]);
            $max = max($max, count(end($partes)));
        }
        $h = $max * $alto + 1.6;
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage();
        }
        $x = 15.0;
        $y = $this->GetY();
        foreach ($celdas as $i => $c) {
            $this->letra($c[3] ?? '', $tam);
            foreach ($partes[$i] as $k => $r) {
                $this->SetXY($x, $y + 0.8 + $k * $alto);
                $this->Cell($c[0], $alto, $r, 0, 0, $c[2] ?? 'L');
            }
            $x += $c[0];
        }
        $this->SetDrawColor(...self::LINEA);
        $this->Line(15, $y + $h, 195, $y + $h);
        $this->SetXY(15, $y + $h);
    }

    protected function titulo(string $s): void
    {
        $this->letra('B', 20);
        $this->Cell(0, 10, self::t($s), 0, 1);
    }

    protected function sub(string $s): void
    {
        $this->Ln(4);
        if ($this->GetY() > $this->PageBreakTrigger - 25) {
            $this->AddPage();
        }
        $this->letra('B', 12);
        $this->Cell(0, 7, self::t($s), 0, 1);
    }

    protected function nota(string $s): void
    {
        $this->letra('', 9, self::GRIS);
        $this->MultiCell(0, 4.4, self::t($s));
    }
}
