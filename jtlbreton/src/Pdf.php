<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Minimal dependency-free PDF writer (A4, Helvetica/Helvetica-Bold, WinAnsiEncoding).
 * Supports wrapped paragraphs, filled boxes and simple tables with page breaks.
 */
final class Pdf
{
    public const W      = 595.28;
    public const H      = 841.89;
    public const M      = 40.0;
    public const RED    = [0.80, 0.13, 0.17];
    public const ORANGE = [0.85, 0.42, 0.05];
    public const BLUE   = [0.05, 0.45, 0.65];
    public const GREEN  = [0.10, 0.53, 0.33];
    public const GREY   = [0.42, 0.46, 0.49];
    public const BLACK  = [0.0, 0.0, 0.0];

    private const REG  = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556,
        556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222,
        222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    private const BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556,
        556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278,
        278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];
    /** cp1252 bytes > 126 measured like their base letter */
    private const ALIAS = ["\xE4" => 'a', "\xF6" => 'o', "\xFC" => 'u', "\xC4" => 'A', "\xD6" => 'O', "\xDC" => 'U', "\xDF" => 'B',
        "\xE9" => 'e', "\xE8" => 'e', "\xE0" => 'a', "\x84" => ',', "\x93" => '"', "\x94" => '"', "\x96" => 'n', "\x97" => 'm',
        "\x85" => 'm', "\xD7" => 'x', "\xB7" => '.', "\xA7" => 's', "\xB0" => 'o'];

    /** @var string[][] */
    private array $pages = [];
    private float $y     = 0.0;

    public function __construct(private string $footer = '')
    {
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->pages[] = [];
        $this->y       = self::H - self::M;
    }

    public function y(): float
    {
        return $this->y;
    }

    public function space(float $h): void
    {
        $this->y -= $h;
    }

    public function ensure(float $h): void
    {
        if ($this->y - $h < self::M + 20) {
            $this->addPage();
        }
    }

    public function width(string $utf8, float $size, bool $bold = false): float
    {
        return $this->widthRaw(self::enc($utf8), $size, $bold);
    }

    /**
     * @return string[] cp1252 lines
     */
    public function wrap(string $utf8, float $size, float $maxW, bool $bold = false): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', self::enc($utf8)) ?: [] as $para) {
            $line = '';
            foreach (preg_split('/ +/', $para) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->widthRaw($try, $size, $bold) > $maxW) {
                    $out[] = $line;
                    $line  = $word;
                } else {
                    $line = $try;
                }
                while ($this->widthRaw($line, $size, $bold) > $maxW && strlen($line) > 1) {
                    $cut = strlen($line) - 1;
                    while ($cut > 1 && $this->widthRaw(substr($line, 0, $cut), $size, $bold) > $maxW) {
                        --$cut;
                    }
                    $out[] = substr($line, 0, $cut);
                    $line  = substr($line, $cut);
                }
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * @param float[] $color
     */
    public function text(string $utf8, float $size = 9.0, bool $bold = false, array $color = self::BLACK, float $indent = 0.0, float $lead = 1.3): void
    {
        $maxW = self::W - 2 * self::M - $indent;
        foreach ($this->wrap($utf8, $size, $maxW, $bold) as $line) {
            $this->ensure($size * $lead);
            $this->y -= $size * $lead;
            $this->put(self::M + $indent, $this->y + $size * 0.25, $line, $size, $bold, $color);
        }
    }

    public function heading(string $utf8, float $size = 13.0): void
    {
        $this->ensure($size * 3.2);
        $this->y -= $size * 0.8;
        $this->text($utf8, $size, true, [0.1, 0.15, 0.25]);
        $this->rect(self::M, $this->y - 3, self::W - 2 * self::M, 0.8, [0.75, 0.78, 0.82]);
        $this->y -= 8;
    }

    /**
     * Coloured left bar + light background with wrapped lines.
     *
     * @param float[]                                         $color
     * @param array<int, array{0: string, 1?: bool, 2?: float}> $lines text, bold, size
     */
    public function box(array $lines, array $color, float $pad = 6.0): void
    {
        $maxW    = self::W - 2 * self::M - 2 * $pad - 4;
        $wrapped = [];
        $h       = 2 * $pad;
        foreach ($lines as $l) {
            $size      = $l[2] ?? 9.0;
            $ws        = $this->wrap($l[0], $size, $maxW, $l[1] ?? false);
            $wrapped[] = [$ws, $l[1] ?? false, $size];
            $h        += count($ws) * $size * 1.3;
        }
        $this->ensure($h + 4);
        $top = $this->y;
        $bg  = array_map(static fn(float $c): float => 1 - (1 - $c) * 0.08, $color);
        $this->rect(self::M, $top - $h, self::W - 2 * self::M, $h, $bg);
        $this->rect(self::M, $top - $h, 3, $h, $color);
        $y = $top - $pad;
        foreach ($wrapped as [$ws, $bold, $size]) {
            foreach ($ws as $line) {
                $y -= $size * 1.3;
                $this->put(self::M + 4 + $pad, $y + $size * 0.25, $line, $size, $bold, self::BLACK);
            }
        }
        $this->y = $top - $h - 6;
    }

    /**
     * @param array<int, array{0: string, 1: string, 2?: float[]}> $cards label, value, value colour
     */
    public function cards(array $cards): void
    {
        $gap = 8.0;
        $n   = count($cards);
        $w   = (self::W - 2 * self::M - $gap * ($n - 1)) / $n;
        $h   = 54.0;
        $this->ensure($h + 6);
        $top = $this->y;
        foreach ($cards as $i => $c) {
            $x = self::M + $i * ($w + $gap);
            $this->rect($x, $top - $h, $w, $h, [0.96, 0.97, 0.98]);
            $this->rect($x, $top - 2, $w, 2, $c[2] ?? self::GREY);
            $this->put($x + 7, $top - 16, self::enc(mb_strtoupper($c[0])), 6.5, true, self::GREY);
            $vs = $this->widthRaw(self::enc($c[1]), 16, true) > $w - 14 ? 10.0 : 16.0;
            foreach (array_slice($this->wrap($c[1], $vs, $w - 14, true), 0, 2) as $j => $line) {
                $this->put($x + 7, $top - 36 - $j * $vs * 1.15, $line, $vs, true, $c[2] ?? self::BLACK);
            }
        }
        $this->y = $top - $h - 10;
    }

    /**
     * @param string[]                                                        $head
     * @param float[]                                                         $widths fractions of content width
     * @param array<int, array<int, string|array{0: string, 1?: float[], 2?: bool}>> $rows
     */
    public function table(array $head, array $widths, array $rows, float $size = 7.5): void
    {
        $total = self::W - 2 * self::M;
        $ws    = array_map(static fn(float $f): float => $f * $total, $widths);
        $pad   = 3.0;
        $lh    = $size * 1.25;
        $drawHead = function () use ($head, $ws, $pad, $size, $lh): void {
            $this->ensure(4 * $lh + 4 * $pad + 14);
            $this->rect(self::M, $this->y - $lh - 2 * $pad, array_sum($ws), $lh + 2 * $pad, [0.88, 0.90, 0.93]);
            $x = self::M;
            foreach ($head as $i => $hd) {
                $this->put($x + $pad, $this->y - $pad - $lh + $size * 0.3, self::enc($hd), $size, true, self::BLACK);
                $x += $ws[$i];
            }
            $this->y -= $lh + 2 * $pad;
        };
        $drawHead();
        foreach ($rows as $ri => $row) {
            $cells = [];
            $maxL  = 1;
            foreach ($row as $i => $cell) {
                [$txt, $col, $bold] = is_array($cell) ? [$cell[0], $cell[1] ?? self::BLACK, $cell[2] ?? false] : [$cell, self::BLACK, false];
                $lines   = $this->wrap((string)$txt, $size, $ws[$i] - 2 * $pad, $bold);
                $cells[] = [$lines, $col, $bold];
                $maxL    = max($maxL, count($lines));
            }
            $h = $maxL * $lh + 2 * $pad;
            if ($this->y - $h < self::M + 20) {
                $this->addPage();
                $drawHead();
            }
            if ($ri % 2 === 1) {
                $this->rect(self::M, $this->y - $h, array_sum($ws), $h, [0.975, 0.98, 0.985]);
            }
            $x = self::M;
            foreach ($cells as $i => [$lines, $col, $bold]) {
                foreach ($lines as $j => $line) {
                    $this->put($x + $pad, $this->y - $pad - ($j + 1) * $lh + $size * 0.3, $line, $size, $bold, $col);
                }
                $x += $ws[$i];
            }
            $this->y -= $h;
            $this->rect(self::M, $this->y, array_sum($ws), 0.4, [0.85, 0.87, 0.9]);
        }
        $this->y -= 8;
    }

    public function output(): string
    {
        $n    = count($this->pages);
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids    = [];
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $id      = 5;
        foreach ($this->pages as $i => $ops) {
            $foot  = $this->footer . '   ·   Seite ' . ($i + 1) . ' von ' . $n;
            $ops[] = $this->op(self::M, 22, self::enc($foot), 7, false, self::GREY);
            $data  = implode("\n", $ops);
            $filter = '';
            if (function_exists('gzcompress')) {
                $data   = (string)gzcompress($data, 6);
                $filter = ' /Filter /FlateDecode';
            }
            $objs[$id + 1] = '<< /Length ' . strlen($data) . $filter . " >>\nstream\n" . $data . "\nendstream";
            $objs[$id]     = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($id + 1) . ' 0 R >>';
            $kids[]        = $id . ' 0 R';
            $id           += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        ksort($objs);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        foreach ($objs as $k => $body) {
            $off[$k] = strlen($pdf);
            $pdf    .= $k . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($off as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf . 'trailer << /Size ' . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    public static function enc(string $utf8): string
    {
        $utf8 = strtr($utf8, ['→' => '->', '←' => '<-', '−' => '-', '✓' => 'OK', '≥' => '>=', '≤' => '<=', "\t" => ' ']);
        $out  = @mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');

        return is_string($out) ? $out : (string)preg_replace('/[^\x20-\x7E]/', '?', $utf8);
    }

    /**
     * @param float[] $rgb
     */
    private function rect(float $x, float $y, float $w, float $h, array $rgb): void
    {
        $this->pages[array_key_last($this->pages)][] = sprintf('%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f', $rgb[0], $rgb[1], $rgb[2], $x, $y, $w, $h);
    }

    /**
     * @param float[] $rgb
     */
    private function put(float $x, float $y, string $cp1252, float $size, bool $bold, array $rgb): void
    {
        $this->pages[array_key_last($this->pages)][] = $this->op($x, $y, $cp1252, $size, $bold, $rgb);
    }

    /**
     * @param float[] $rgb
     */
    private function op(float $x, float $y, string $cp1252, float $size, bool $bold, array $rgb): string
    {
        $s = strtr($cp1252, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);

        return sprintf('BT %.3F %.3F %.3F rg /%s %.1F Tf %.2F %.2F Td (%s) Tj ET', $rgb[0], $rgb[1], $rgb[2], $bold ? 'F2' : 'F1', $size, $x, $y, $s);
    }

    private function widthRaw(string $cp1252, float $size, bool $bold): float
    {
        $tbl = $bold ? self::BOLD : self::REG;
        $w   = 0;
        $len = strlen($cp1252);
        for ($i = 0; $i < $len; ++$i) {
            $ch = $cp1252[$i];
            $ch = self::ALIAS[$ch] ?? $ch;
            $o  = ord($ch);
            $w += $o >= 32 && $o <= 126 ? $tbl[$o - 32] : 556;
        }

        return $w * $size / 1000;
    }
}
