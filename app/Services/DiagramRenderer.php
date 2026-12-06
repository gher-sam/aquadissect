<?php

namespace App\Services;

/** Renders local, trusted diagrams from text and already validated PNG/JPEG figures. */
final class DiagramRenderer
{
    private const WIDTH = 1280;

    private const MARGIN = 42;

    public function png(array $diagram): string
    {
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');
        $bold = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        $width = self::WIDTH - 2 * self::MARGIN;
        $tree = $diagram['kind'] === 'tree';
        $cards = [];
        $compact = $diagram['embedded'] ?? false;
        $title = $compact ? [] : $this->lines($diagram['title'], $width, 26, $bold);
        $caption = $compact ? [] : $this->lines($diagram['caption'] ?? '', $width, 15, $font);
        $y = $compact ? 0 : 48 + count($title) * 46 + count($caption) * 29;
        $top = $y + 10;
        $bottom = $top;
        foreach ($diagram['steps'] as $index => $step) {
            $indent = $tree ? 42 * ($step['depth'] ?? 0) : 0;
            $single = $tree || count($diagram['steps']) === 1;
            $w = $single ? $width - $indent : intdiv($width - 24, 2);
            $x = self::MARGIN + ($single ? $indent : ($index % 2) * ($w + 24));
            if ($single || $index % 2 === 0) {
                $top = $bottom + 18;
            }
            $label = ($step['number'] ?? ($diagram['kind'] === 'sequence' ? $index + 1 : '')).'';
            $heading = $this->lines(($label !== '' ? $label.'   ' : '').$step['heading'], $w - 44, 19, $bold);
            $body = $this->lines($step['body'] ?? '', $w - 44, 15, $font);
            $credit = $this->lines(implode("\n", array_filter([$step['caption'] ?? '', $step['credit'] ?? ''])), $w - 44, 13, $font);
            $imageH = ! empty($step['image']) ? 168 : 0;
            $h = 32 + count($heading) * 34 + count($body) * 27 + count($credit) * 24 + $imageH;
            $cards[] = compact('x', 'w', 'top', 'h', 'heading', 'body', 'credit', 'imageH') + ['image' => $step['image'] ?? null, 'parent' => $step['parent'] ?? null, 'id' => $step['id'] ?? ''];
            $bottom = max($bottom, $top + $h);
        }
        $source = $this->lines($diagram['source'] ?? '', $width, 13, $font);
        $im = imagecreatetruecolor(self::WIDTH, $bottom + count($source) * 26 + 58);
        $white = imagecolorallocate($im, 255, 255, 255);
        $ink = imagecolorallocate($im, 24, 51, 66);
        $teal = imagecolorallocate($im, 17, 95, 111);
        $muted = imagecolorallocate($im, 64, 86, 99);
        $fill = imagecolorallocate($im, 239, 247, 247);
        $line = imagecolorallocate($im, 121, 158, 164);
        imagefill($im, 0, 0, $white);
        imageantialias($im, true);
        $draw = static function (array $lines, int $x, int &$base, int $size, int $spacing, string $face, int $color) use ($im) {
            foreach ($lines as $text) {
                imagettftext($im, $size, 0, $x, $base, $color, $face, $text);
                $base += $spacing;
            }
        };
        $cursor = 54;
        $draw($title, self::MARGIN, $cursor, 26, 46, $bold, $ink);
        $draw($caption, self::MARGIN, $cursor, 15, 29, $font, $muted);
        $positions = array_column($cards, null, 'id');
        foreach ($cards as $c) {
            $x = $c['x'];
            $y = $c['top'];
            if ($tree && isset($positions[$c['parent']])) {
                $p = $positions[$c['parent']];
                $rail = $x - 15;
                imageline($im, $rail, $p['top'] + $p['h'], $rail, $y + 30, $line);
                imageline($im, $rail, $y + 30, $x, $y + 30, $line);
            }
        }
        foreach ($cards as $c) {
            $x = $c['x'];
            $y = $c['top'];
            imagefilledrectangle($im, $x, $y, $x + $c['w'], $y + $c['h'], $fill);
            imagefilledrectangle($im, $x, $y, $x + 5, $y + $c['h'], $teal);
            $cursor = $y + 38;
            $draw($c['heading'], $x + 21, $cursor, 19, 34, $bold, $teal);
            $draw($c['body'], $x + 21, $cursor, 15, 27, $font, $ink);
            if ($c['imageH']) {
                $raw = base64_decode(substr($c['image'], strpos($c['image'], ',') + 1), true);
                $img = imagecreatefromstring($raw);
                $ratio = min(($c['w'] - 44) / imagesx($img), ($c['imageH'] - 8) / imagesy($img));
                $iw = max(1, (int) round(imagesx($img) * $ratio));
                $ih = max(1, (int) round(imagesy($img) * $ratio));
                imagecopyresampled($im, $img, $x + intdiv($c['w'] - $iw, 2), $cursor - 14, 0, 0, $iw, $ih, imagesx($img), imagesy($img));
                unset($img, $raw);
                $cursor += $c['imageH'];
            }
            $draw($c['credit'], $x + 21, $cursor, 13, 24, $font, $muted);
        }
        $cursor = $bottom + 32;
        $draw($source, self::MARGIN, $cursor, 13, 26, $font, $muted);
        ob_start();
        try {
            imagepng($im, null, 6);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $alt = $diagram['text'] ?? implode("\n", array_map(fn ($step) => $step['heading']."\n".($step['body'] ?? ''), $diagram['steps']));
        // Standard uncompressed UTF-8 PNG Description, before the IEND chunk.
        $description = "Description\0\0\0\0\0".$alt;
        $chunk = pack('N', strlen($description)).'iTXt'.$description.pack('N', crc32('iTXt'.$description));

        return substr($bytes, 0, -12).$chunk.substr($bytes, -12);
    }

    private function lines(string $text, int $width, int $size, string $font): array
    {
        $result = [];
        $fits = static function (string $s) use ($font, $size, $width) {
            $box = imagettfbbox($size, 0, $font, $s);

            return $width >= $box[2] - $box[0];
        };
        foreach (preg_split('/\R/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $para) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($para), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $trial = $line === '' ? $word : $line.' '.$word;
                if ($fits($trial)) {
                    $line = $trial;

                    continue;
                }
                if ($line !== '') {
                    $result[] = $line;
                }
                $line = '';
                if (! $fits($word)) {
                    foreach (mb_str_split($word) as $char) {
                        if ($line !== '' && ! $fits($line.$char)) {
                            $result[] = $line;
                            $line = '';
                        }
                        $line .= $char;
                    }
                } else {
                    $line = $word;
                }
            }
            if ($line !== '') {
                $result[] = $line;
            }
        }

        return $result;
    }
}
