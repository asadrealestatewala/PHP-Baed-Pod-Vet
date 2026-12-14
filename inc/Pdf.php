<?php

/**
 * A small PDF writer for invoices, slips and summaries. It needs no extension
 * beyond what PHP 7.0 ships with, so it runs on basic shared hosting.
 * Text uses the built-in Helvetica fonts (WinAnsi), A4 pages.
 */
final class Pdf
{
    const W = 595.0;
    const H = 842.0;
    const MARGIN = 40.0;

    private $pages = array();
    private $ops = '';
    private $y = 0.0;

    public function __construct()
    {
        $this->newPage();
    }

    public function newPage()
    {
        if ($this->ops !== '') {
            $this->pages[] = $this->ops;
        }
        $this->ops = '';
        $this->y = self::H - self::MARGIN;
    }

    private function ensure($height)
    {
        if ($this->y - $height < self::MARGIN) {
            $this->newPage();
        }
    }

    public static function enc($text)
    {
        $text = (string) $text;
        $out = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text) : false;
        if ($out === false) {
            $out = preg_replace('/[^\x20-\x7E]/', '?', $text);
        }
        return str_replace(array('\\', '(', ')', "\r", "\n"), array('\\\\', '\\(', '\\)', '', ' '), $out);
    }

    /** Rough Helvetica width, good enough for right alignment and wrapping. */
    public static function width($text, $size, $bold = false)
    {
        $w = 0.0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($c === ' ' || $c === '.' || $c === ',' || $c === ':' || $c === 'i' || $c === 'l' || $c === 'j' || $c === '|' || $c === '!' || $c === '\'') {
                $w += 0.278;
            } elseif ($c === 'm' || $c === 'w' || $c === 'M' || $c === 'W') {
                $w += 0.86;
            } elseif (ctype_upper($c)) {
                $w += 0.68;
            } elseif (ctype_digit($c)) {
                $w += 0.556;
            } else {
                $w += 0.53;
            }
        }
        return $w * $size * ($bold ? 1.06 : 1.0);
    }

    private function put($x, $y, $text, $size, $bold)
    {
        $this->ops .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, self::enc($text));
    }

    /** Wrap text to a width; returns the lines. */
    public static function wrap($text, $width, $size, $bold = false)
    {
        $lines = array();
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $para) {
            $words = preg_split('/\s+/', trim($para));
            $line = '';
            foreach ($words as $word) {
                $try = $line === '' ? $word : $line.' '.$word;
                if ($line !== '' && self::width(self::enc($try), $size, $bold) > $width) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    public function text($text, $size = 10, $bold = false, $align = 'left')
    {
        $usable = self::W - 2 * self::MARGIN;
        foreach (self::wrap($text, $usable, $size, $bold) as $line) {
            $this->ensure($size + 4);
            $this->y -= $size + 4;
            $x = self::MARGIN;
            if ($align !== 'left') {
                $w = self::width(self::enc($line), $size, $bold);
                $x = $align === 'right' ? self::W - self::MARGIN - $w : (self::W - $w) / 2;
            }
            $this->put($x, $this->y, $line, $size, $bold);
        }
    }

    public function gap($h = 8)
    {
        $this->y -= $h;
    }

    public function rule()
    {
        $this->ensure(6);
        $this->y -= 4;
        $this->ops .= sprintf("0.75 G 0.6 w %.2F %.2F m %.2F %.2F l S 0 G\n", self::MARGIN, $this->y, self::W - self::MARGIN, $this->y);
        $this->y -= 4;
    }

    /**
     * A table row. $cols: list of array(text, widthFraction, align).
     * Long text in a column wraps inside it.
     */
    public function row(array $cols, $size = 9.5, $bold = false)
    {
        $usable = self::W - 2 * self::MARGIN;
        $wrapped = array();
        $max = 1;
        foreach ($cols as $c) {
            $w = $usable * $c[1] - 6;
            $l = self::wrap($c[0], $w, $size, $bold);
            $wrapped[] = $l;
            $max = max($max, count($l));
        }
        $this->ensure(($size + 4) * $max + 2);
        $x = self::MARGIN;
        foreach ($cols as $i => $c) {
            $w = $usable * $c[1];
            $align = isset($c[2]) ? $c[2] : 'left';
            foreach ($wrapped[$i] as $n => $line) {
                $ly = $this->y - ($size + 4) * ($n + 1);
                $lx = $x;
                if ($align === 'right') {
                    $lx = $x + $w - 4 - self::width(self::enc($line), $size, $bold);
                }
                $this->put($lx, $ly, $line, $size, $bold);
            }
            $x += $w;
        }
        $this->y -= ($size + 4) * $max + 2;
    }

    /** Label/value pairs, two per line. */
    public function pairs(array $pairs, $size = 9.5)
    {
        $chunk = array_chunk($pairs, 2, true);
        foreach ($chunk as $two) {
            $cols = array();
            foreach ($two as $k => $v) {
                $cols[] = array($k.': '.$v, 0.5);
            }
            $this->row($cols, $size);
        }
    }

    public function output()
    {
        $pages = $this->pages;
        $pages[] = $this->ops;
        $objs = array();
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = array();
        $n = 5;
        foreach ($pages as $content) {
            $pageId = $n++;
            $contentId = $n++;
            $kids[] = $pageId.' 0 R';
            $objs[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::W.' '.self::H.'] '
                .'/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objs[$contentId] = '<< /Length '.strlen($content).' >>'."\nstream\n".$content."endstream";
        }
        $objs[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objs);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = array();
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= $id." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        $out .= "trailer\n<< /Size ".(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
        return $out;
    }
}
