<?php
declare(strict_types=1);

namespace Exploradores;

require_once __DIR__ . '/Hoja.php';

/**
 * PDF para el docente con todas las preguntas por categoría, sus opciones y la respuesta correcta.
 * Se arma al descargarlo, así siempre coincide con preguntas.json. Lleva las respuestas: nunca va en public/.
 */
final class Cuestionario extends Hoja
{
    public const ARCHIVO = 'exploradores-preguntas-y-respuestas.pdf';
    private const NIVELES = [1 => 'Fácil', 2 => 'Media', 3 => 'Difícil'];
    private const ALTO = 4.6;

    /** @var array<string,int> página en que empieza cada categoría */
    private array $paginas = [];

    /** @param array<string,int> $indice */
    private function __construct(private Juego $juego, private array $indice)
    {
        parent::__construct('Exploradores del Sistema Solar: preguntas y respuestas');
        $this->armar();
    }

    /** La primera pasada averigua en qué página cae cada categoría, para el índice. */
    public static function crear(Juego $juego): self
    {
        return new self($juego, (new self($juego, []))->paginas);
    }

    public function Footer(): void
    {
        $this->pie('Preguntas y respuestas');
    }

    /** Las opciones en un orden fijo pero mezclado: en el archivo la correcta casi siempre va primera. */
    public static function opciones(array $p): array
    {
        $op = $p['op'];
        if ($p['tipo'] === 'om') {
            uksort($op, static fn (int $a, int $b): int => md5("{$p['id']}-$a") <=> md5("{$p['id']}-$b"));
        }
        return $op;
    }

    /** @return array<string,array> categorías en el orden del tablero, con las generales al final */
    private function categorias(): array
    {
        $out = [];
        foreach ($this->juego->tablero['casilleros'] as $c) {
            if ($c['tema'] !== 'General') {
                $out[$c['tema']] = [];
            }
        }
        $out['General'] = [];
        foreach ($this->juego->preguntas() as $p) {
            $out[$p['tema']][$p['lugar'] ?? -1][] = $p;
        }
        foreach ($out as &$grupos) {
            ksort($grupos);
        }
        return array_filter($out);
    }

    private function lugar(string $tema, int $lugar): string
    {
        if ($lugar < 0) {
            return $tema === 'General' ? 'El Sistema Solar' : "Sobre $tema";
        }
        foreach ($this->juego->tablero['casilleros'] as $i => $c) {
            if ($c['tema'] === $tema && ($c['lugar'] ?? $i) === $lugar) {
                return $c['nombre'];
            }
        }
        return 'Otras';
    }

    private function armar(): void
    {
        $cat = $this->categorias();
        $nombre = static fn (string $t): string => $t === 'General' ? 'Sistema Solar en general' : $t;
        $this->AddPage();
        $this->titulo('Preguntas y respuestas');
        $this->nota('Exploradores del Sistema Solar · ' . count($this->juego->preguntas()) . ' preguntas · Para uso del docente');
        $this->Ln(5);
        $this->fila([[110, 'Categoría', 'L', 'B'], [35, 'Preguntas', 'R', 'B'], [35, 'Página', 'R', 'B']], 11, 6);
        $enlaces = [];
        foreach ($cat as $tema => $grupos) {
            $enlaces[$tema] = $this->AddLink();
            $y = $this->GetY();
            $this->fila([[110, $nombre($tema)], [35, (string)array_sum(array_map('count', $grupos)), 'R'], [35, (string)($this->indice[$tema] ?? ''), 'R']], 11, 6);
            $this->Link(15, $y, 180, $this->GetY() - $y, $enlaces[$tema]);
        }
        $this->Ln(5);
        $this->nota('La respuesta correcta está en negrita y con una marca. En el juego las opciones salen en otro orden, porque se mezclan cada vez.');
        $n = 0;
        foreach ($cat as $tema => $grupos) {
            $this->AddPage();
            $this->paginas[$tema] = $this->PageNo();
            $this->SetLink($enlaces[$tema]);
            $this->titulo($nombre($tema));
            foreach ($grupos as $lugar => $preguntas) {
                foreach ($preguntas as $i => $p) {
                    $this->pregunta(++$n, $p, $i === 0 ? $this->lugar($tema, $lugar) : null);
                }
            }
        }
    }

    /** Una pregunta entera, sin cortarla entre dos páginas. */
    private function pregunta(int $n, array $p, ?string $subtitulo): void
    {
        $this->letra('B', 10.5);
        $texto = $this->renglones($p['texto'], 154);
        $opciones = [];
        foreach (self::opciones($p) as $k => $o) {
            $this->letra($k === $p['ok'] ? 'B' : '', 10);
            $opciones[] = [$k === $p['ok'], $this->renglones($o, 160)];
        }
        $this->letra('', 9);
        $explica = $this->renglones($p['explica'], 170);
        $alto = self::ALTO * (count($texto) + array_sum(array_map(static fn ($o) => count($o[1]), $opciones)) + count($explica)) + 5;
        if ($this->GetY() + $alto + ($subtitulo === null ? 0 : 12) > $this->PageBreakTrigger) {
            $this->AddPage();
        }
        if ($subtitulo !== null) {
            $this->Ln(2);
            $this->letra('B', 12, self::GRIS);
            $this->Cell(0, 7, self::t($subtitulo), 0, 1);
            $this->Ln(1);
        }
        $y = $this->GetY();
        $this->letra('', 8, self::GRIS);
        $this->SetXY(175, $y);
        $this->Cell(20, self::ALTO, self::t(self::NIVELES[$p['nivel']] ?? ''), 0, 0, 'R');
        $this->letra('B', 10.5);
        $this->SetXY(15, $y);
        $this->Cell(10, self::ALTO, "$n.");
        $y = $this->bloque($texto, 25, $y);
        foreach ($opciones as $i => [$bien, $r]) {
            if ($bien) {
                $this->SetDrawColor(...self::TINTA);
                $this->SetLineWidth(0.6);
                $this->Line(20.2, $y + 2.4, 21.4, $y + 3.6);
                $this->Line(21.4, $y + 3.6, 23.8, $y + 0.9);
                $this->SetLineWidth(0.2);
            }
            $this->letra($bien ? 'B' : '', 10);
            $this->SetXY(25, $y);
            $this->Cell(6, self::ALTO, chr(65 + $i) . ')');
            $y = $this->bloque($r, 31, $y);
        }
        $this->letra('', 9, self::GRIS);
        $y = $this->bloque($explica, 25, $y + 0.6);
        $this->SetXY(15, $y + 3.4);
    }

    /** @param string[] $renglones */
    private function bloque(array $renglones, float $x, float $y): float
    {
        foreach ($renglones as $r) {
            $this->SetXY($x, $y);
            $this->Cell(0, self::ALTO, $r);
            $y += self::ALTO;
        }
        return $y;
    }
}
