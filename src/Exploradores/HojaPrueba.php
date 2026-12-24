<?php
declare(strict_types=1);

namespace Exploradores;

require_once __DIR__ . '/Hoja.php';
require_once __DIR__ . '/Prueba.php';

/**
 * PDF de la prueba individual: dos carillas por estudiante, para imprimir en doble faz.
 * Adelante van los datos, el cuadro de respuestas que lee la cámara y las primeras preguntas; atrás, el resto.
 */
final class HojaPrueba extends Hoja
{
    private const TAMANOS = [11, 10.5, 10, 9.5, 9];
    private const MARGEN = 12.0;
    private const COLUMNA = 89.5;
    private const ENTRE = 7.0;
    private const NUMERO = 7.0;
    private const LETRA = 5.2;
    private const SEPARA = 2.6;
    private const CUADRO_X = 15.5;
    private const CUADRO_Y = 50.5;
    /** Desde y hasta dónde van las preguntas en cada carilla. */
    private const ALTOS = [[113.0, 285.0], [25.0, 285.0]];

    /** @var array<string,array> */
    private array $medidas = [];

    public function __construct(string $titulo = 'Prueba individual')
    {
        parent::__construct($titulo);
        $this->SetAutoPageBreak(false);
        $this->cMargin = 0;
    }

    /** Desde y hasta dónde van las preguntas. En la versión larga el cuadro de respuestas ocupa más. */
    private static function altos(bool $larga, int $carilla): array
    {
        [$desde, $hasta] = self::ALTOS[$carilla];
        return [$desde + ($carilla === 0 ? Prueba::cuadro($larga)['alto'] - Prueba::CUADRO['alto'] : 0), $hasta];
    }

    private static function alto(float $tam): float
    {
        return $tam * 0.405;
    }

    /** Renglones y alto de una pregunta. Las opciones cortas van de a dos por renglón. */
    private function medir(array $q, float $tam): array
    {
        $k = "$tam|{$q['texto']}|" . implode('|', $q['op']);
        if (isset($this->medidas[$k])) {
            return $this->medidas[$k];
        }
        // renglones() deja 2 mm libres a la derecha: acá no hacen falta.
        $ancho = self::COLUMNA - self::NUMERO + 2;
        $this->letra('B', $tam);
        $texto = $this->renglones($q['texto'], $ancho);
        $this->letra('', $tam);
        $dobles = max(array_map(fn ($o) => $this->GetStringWidth(self::t($o)), $q['op'])) <= ($ancho - 2) / 2 - self::LETRA - 2;
        $op = array_map(fn ($o) => $this->renglones($o, $ancho - self::LETRA), $q['op']);
        $filas = $dobles ? 2 : array_sum(array_map('count', $op));
        return $this->medidas[$k] = ['texto' => $texto, 'op' => $op, 'dobles' => $dobles, 'alto' => (count($texto) + $filas) * self::alto($tam) + 0.8];
    }

    /** Reparte las preguntas en las cuatro columnas sin cortar ninguna. Devuelve null si no entran. */
    private function repartir(array $preguntas, float $tam, bool $larga): ?array
    {
        $cols = [[]];
        $y = 0.0;
        foreach ($preguntas as $i => $q) {
            $h = $this->medir($q, $tam)['alto'];
            $c = count($cols) - 1;
            [$desde, $hasta] = self::altos($larga, intdiv($c, 2));
            if ($y + $h > $hasta - $desde) {
                if ($c === 3) {
                    return null;
                }
                $cols[] = [];
                $y = 0.0;
                $c++;
            }
            $cols[$c][] = $i;
            $y += $h + self::SEPARA;
        }
        return $this->emparejar($cols, $preguntas, $tam);
    }

    /** En la última carilla, deja las dos columnas lo más parejas posible. */
    private function emparejar(array $cols, array $preguntas, float $tam): array
    {
        $c = count($cols) > 2 ? 2 : 0;
        $cuales = array_merge(...array_slice($cols, $c));
        $alto = fn (array $x): float => array_sum(array_map(fn ($i) => $this->medir($preguntas[$i], $tam)['alto'] + self::SEPARA, $x));
        $mejor = null;
        for ($k = 1; $k <= count($cuales); $k++) {
            $a = array_slice($cuales, 0, $k);
            $b = array_slice($cuales, $k);
            $max = max($alto($a), $alto($b));
            if ($mejor === null || $max < $mejor) {
                $mejor = $max;
                $cols[$c] = $a;
                $cols[$c + 1] = $b;
            }
        }
        return $cols;
    }

    /** Si entran con una letra cómoda, de 9,5 puntos o más. */
    public function entra(array $preguntas, bool $larga = false): bool
    {
        return $this->repartir($preguntas, 9.5, $larga) !== null;
    }

    /** @param int[] $hojas las que se imprimen; el tamaño de letra es el mismo para todas las de la misma versión */
    public function crear(int $id, array $p, string $clase, array $hojas): self
    {
        $todas = [[], []];
        foreach (array_keys($p['hojas']) as $n) {
            $todas[(int)Prueba::esLarga($n)][$n] = Prueba::preguntas($p, $n);
        }
        $tam = [];
        foreach ($todas as $larga => $lista) {
            foreach (self::TAMANOS as $tam[$larga]) {
                if (!array_filter($lista, fn ($q) => $this->repartir($q, $tam[$larga], (bool)$larga) === null)) {
                    break;
                }
            }
        }
        foreach ($hojas as $n) {
            $larga = (int)Prueba::esLarga($n);
            $this->hoja($id, $n, $p, $clase, $todas[$larga][$n], $tam[$larga]);
        }
        return $this;
    }

    private function hoja(int $id, int $n, array $p, string $clase, array $preguntas, float $tam): void
    {
        $larga = Prueba::esLarga($n);
        $cols = $this->repartir($preguntas, $tam, $larga);
        $codigo = "$id-$n";
        $h = $p['hojas'][$n];
        for ($carilla = 0; $carilla < 2; $carilla++) {
            $this->AddPage();
            $carilla === 0 ? $this->frente($id, $n, $p, $clase, $h['nombre'], $codigo) : $this->dorso($p, $h['nombre'], $codigo);
            $altos = self::altos($larga, $carilla);
            for ($c = 0; $c < 2; $c++) {
                $this->columna($cols[$carilla * 2 + $c] ?? [], $preguntas, $tam, self::MARGEN + $c * (self::COLUMNA + self::ENTRE), $altos, $carilla === 0);
            }
            $this->SetDrawColor(...self::LINEA);
            $x = self::MARGEN + self::COLUMNA + self::ENTRE / 2;
            $this->Line($x, $altos[0], $x, $altos[1]);
            $this->letra('', 8, self::GRIS);
            $this->SetXY(self::MARGEN, 287);
            $this->Cell(93, 4, self::t("Hoja $codigo"));
            $this->Cell(93, 4, self::t($carilla === 0 ? 'Sigue atrás' : 'Fin de la prueba'), 0, 0, 'R');
        }
    }

    private function recortado(string $s, string $estilo, float $tam, float $ancho): string
    {
        $this->letra($estilo, $tam);
        $s = self::t($s);
        while ($this->GetStringWidth($s) > $ancho && $tam > 8) {
            $tam -= 0.5;
            $this->letra($estilo, $tam);
        }
        while ($this->GetStringWidth($s) > $ancho) {
            $s = substr($s, 0, -1);
        }
        return $s;
    }

    private function frente(int $id, int $n, array $p, string $clase, string $nombre, string $codigo): void
    {
        $this->SetXY(self::MARGEN, 9);
        $this->Cell(140, 7, $this->recortado($p['titulo'], 'B', 15, 138));
        $this->letra('', 9.5, self::GRIS);
        $this->SetXY(self::MARGEN, 15.5);
        $this->Cell(140, 5, self::t('Exploradores del Sistema Solar'));
        $this->letra('', 9.5, self::GRIS);
        $this->SetXY(150, 9.5);
        $this->Cell(48, 5, self::t('Fecha: ' . date('d/m/Y', (int)strtotime($p['fecha']))), 0, 0, 'R');
        $this->SetXY(150, 15);
        $this->Cell(48, 5, self::t("Hoja $codigo"), 0, 0, 'R');

        $this->SetDrawColor(...self::TINTA);
        $this->SetLineWidth(0.5);
        $this->Line(self::MARGEN, 22, 198, 22);
        $this->SetLineWidth(0.2);
        $this->letra('', 10, self::GRIS);
        $this->SetXY(self::MARGEN, 24);
        $this->Cell(16, 7, 'Nombre:');
        $this->Cell(116, 7, $this->recortado($nombre, 'B', 14, 114));
        $this->letra('', 10, self::GRIS);
        $this->Cell(12, 7, 'Clase:');
        $this->Cell(42, 7, $this->recortado($clase, 'B', 12, 41));

        $total = count($p['hojas'][$n]['items']);
        $mal = rtrim(rtrim(number_format($p['puntaje']['mal'], 2, ',', ''), '0'), ',');
        $exige = rtrim(rtrim(number_format($total * $p['puntaje']['exigencia'] / 100, 2, ',', ''), '0'), ',');
        $this->letra('', 9.5);
        $this->SetXY(self::MARGEN, 32.5);
        $this->MultiCell(186, 4.3, self::t("Cada pregunta tiene una sola opción correcta. Rellená por completo una burbuja por pregunta, con birome azul o negra. "
            . ($p['puntaje']['mal'] > 0 ? "Correcta +1, incorrecta -$mal, sin responder 0." : 'Correcta +1; las incorrectas no restan.')
            . " Para llegar al 5 se necesitan $exige de $total puntos. No escribas sobre los cuadrados negros ni sobre la tira de casillas."), 0, 'L');
        $this->cuadro($total, Prueba::tira($id, $n), Prueba::cuadro(Prueba::esLarga($n)));
    }

    private function dorso(array $p, string $nombre, string $codigo): void
    {
        $this->SetXY(self::MARGEN, 10);
        $this->Cell(120, 7, $this->recortado($nombre, 'B', 12, 118));
        $this->letra('', 9.5, self::GRIS);
        $this->Cell(66, 7, self::t('Marcá las respuestas en el frente de la hoja'), 0, 0, 'R');
        $this->SetDrawColor(...self::TINTA);
        $this->SetLineWidth(0.5);
        $this->Line(self::MARGEN, 19, 198, 19);
        $this->SetLineWidth(0.2);
    }

    /** El cuadro de respuestas: es lo único que mira la cámara. */
    private function cuadro(int $n, string $tira, array $g): void
    {
        [$x0, $y0] = [self::CUADRO_X, self::CUADRO_Y];
        $this->SetFillColor(0, 0, 0);
        foreach ([[0, 0], [$g['ancho'], 0], [0, $g['alto']], [$g['ancho'], $g['alto']]] as [$x, $y]) {
            $this->Rect($x0 + $x - $g['marca'] / 2, $y0 + $y - $g['marca'] / 2, $g['marca'], $g['marca'], 'F');
        }
        foreach (str_split($tira) as $i => $b) {
            $x = $x0 + $g['tiraX'] + $i * $g['casilla'];
            $y = $y0 + $g['alto'] - $g['tiraAlto'] / 2;
            if ($b === '1') {
                $this->Rect($x, $y, $g['casilla'], $g['tiraAlto'], 'F');
            }
        }
        $this->SetDrawColor(0, 0, 0);
        for ($i = 0; $i < $n; $i++) {
            $c = intdiv($i, $g['filas']);
            $x = $x0 + $g['x'] + $c * $g['entreColumnas'];
            $y = $y0 + $g['y'] + ($i % $g['filas']) * $g['entreFilas'];
            if ($i % $g['filas'] === 0) {
                $this->letra('B', 9);
                foreach (str_split(Prueba::LETRAS) as $k => $l) {
                    $this->SetXY($x + $k * $g['entreBurbujas'] - 3, $y - 7);
                    $this->Cell(6, 4, $l, 0, 0, 'C');
                }
            }
            $this->letra('B', 11);
            $this->SetXY($x - 12, $y - 2.5);
            $this->Cell(8, 5, (string)($i + 1), 0, 0, 'R');
            $this->SetLineWidth(0.3);
            $this->letra('', 7, [165, 165, 165]);
            foreach (str_split(Prueba::LETRAS) as $k => $l) {
                $this->circulo($x + $k * $g['entreBurbujas'], $y, $g['radio']);
                $this->SetXY($x + $k * $g['entreBurbujas'] - 3, $y - 2);
                $this->Cell(6, 4, $l, 0, 0, 'C');
            }
        }
        $this->SetLineWidth(0.2);
    }

    private function circulo(float $x, float $y, float $r): void
    {
        $k = $this->k;
        $c = 0.5523 * $r;
        $p = fn (float ...$v): string => implode(' ', array_map(fn ($i) => sprintf('%.3F', $i % 2 ? ($this->h - $v[$i]) * $k : $v[$i] * $k), array_keys($v)));
        $this->_out($p($x + $r, $y) . ' m '
            . $p($x + $r, $y - $c, $x + $c, $y - $r, $x, $y - $r) . ' c ' . $p($x - $c, $y - $r, $x - $r, $y - $c, $x - $r, $y) . ' c '
            . $p($x - $r, $y + $c, $x - $c, $y + $r, $x, $y + $r) . ' c ' . $p($x + $c, $y + $r, $x + $r, $y + $c, $x + $r, $y) . ' c s');
    }

    /** @param int[] $cuales */
    private function columna(array $cuales, array $preguntas, float $tam, float $x, array $altos, bool $sigue): void
    {
        [$y, $hasta] = $altos;
        $a = self::alto($tam);
        $usado = array_sum(array_map(fn ($i) => $this->medir($preguntas[$i], $tam)['alto'], $cuales));
        // El lugar que sobra se reparte entre las preguntas.
        $libre = count($cuales) > 1 ? ($hasta - $y - $usado) / (count($cuales) - 1) : 0.0;
        $entre = max(self::SEPARA, min($libre, $sigue ? 9.0 : 5.5));
        foreach ($cuales as $i) {
            $m = $this->medir($preguntas[$i], $tam);
            $this->letra('B', $tam);
            $this->SetXY($x, $y);
            $this->Cell(self::NUMERO, $a, ($i + 1) . '.');
            $yy = $y;
            foreach ($m['texto'] as $r) {
                $this->SetXY($x + self::NUMERO, $yy);
                $this->Cell(1, $a, $r);
                $yy += $a;
            }
            $yy += 0.8;
            foreach ($m['op'] as $k => $rs) {
                $xx = $x + self::NUMERO + ($m['dobles'] && $k % 2 ? (self::COLUMNA - self::NUMERO) / 2 : 0);
                $this->letra('B', $tam);
                $this->SetXY($xx, $yy);
                $this->Cell(1, $a, Prueba::LETRAS[$k] . ')');
                $this->letra('', $tam);
                foreach ($m['dobles'] ? [$rs[0]] : $rs as $j => $r) {
                    $this->SetXY($xx + self::LETRA, $yy + $j * $a);
                    $this->Cell(1, $a, $r);
                }
                $yy += $m['dobles'] ? ($k % 2 ? $a : 0) : count($rs) * $a;
            }
            $y += $m['alto'] + $entre;
        }
    }
}
