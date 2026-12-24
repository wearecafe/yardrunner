<?php

namespace App\Share;

use App\Email\ColourSystem;
use App\Support\Files;
use GdImage;
use RuntimeException;

/**
 * Draws a link preview image: 1200 x 630, the size Facebook, LinkedIn,
 * iMessage, Slack and X all accept. Drawn with GD from the fonts and
 * background in resources/share, so it needs no browser or outside service.
 *
 * YardRunner's own pages use the dark brick look of public/og-image.png. A
 * yard's pages use its logo and colours, as its emails do.
 */
class CardImage
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    private const MARGIN = 80;

    /** Larger logos (about 60 MB once decoded) are left off rather than risk running out of memory. */
    private const MAX_LOGO_PIXELS = 12_000_000;

    public function render(ShareCard $card): string
    {
        $image = $card->brand === null ? $this->yardRunner($card) : $this->yard($card);

        ob_start();
        imagepng($image, null, 6);

        return (string) ob_get_clean();
    }

    private function yardRunner(ShareCard $card): GdImage
    {
        $image = imagecreatefrompng(resource_path('share/background.png'));

        if ($image === false) {
            throw new RuntimeException('The link preview background is missing.');
        }

        imagepalettetotruecolor($image);
        $this->text($image, $card, 168, 478, 'Archivo-Bold', 'Archivo-Medium', '#EEEFEC', '#B4B8B3', '#F26B1D');

        return $image;
    }

    private function yard(ShareCard $card): GdImage
    {
        $brand = $card->brand ?? throw new RuntimeException('Not a yard card.');
        $tokens = $brand->tokens();
        $filled = $brand->headerStyle === 'brand';
        $button = ColourSystem::button($tokens);

        $image = $this->canvas(self::WIDTH, self::HEIGHT);
        imagefilledrectangle($image, 0, 0, self::WIDTH, self::HEIGHT, $this->colour($image, $filled ? $button['fill'] : $tokens['surface']));

        if (! $filled) {
            imagefilledrectangle($image, 0, 0, self::WIDTH, 23, $this->colour($image, $tokens['primary']));
        }

        $logo = $this->logo($brand->logoPath);
        $top = 80;

        if ($logo !== null) {
            $scale = min(420 / imagesx($logo), 130 / imagesy($logo));
            [$width, $height] = [max(1, (int) round(imagesx($logo) * $scale)), max(1, (int) round(imagesy($logo) * $scale))];
            imagecopyresampled($image, $logo, self::MARGIN, 88, 0, 0, $width, $height, imagesx($logo), imagesy($logo));
            $top = 88 + $height + 30;
        }

        $this->text(
            $image, $card, $top, 570, 'IBMPlexSans-Bold', 'IBMPlexSans-Regular',
            $filled ? $button['text'] : $tokens['ink'],
            $filled ? $button['text'] : $tokens['muted'],
            $filled ? $button['text'] : $tokens['primary_strong'],
        );

        return $image;
    }

    /**
     * The label, headline and summary, centred between two heights. The
     * headline takes the largest size that fits three lines.
     */
    private function text(GdImage $image, ShareCard $card, int $top, int $bottom, string $bold, string $regular, string $ink, string $muted, string $accent): void
    {
        $width = self::WIDTH - 2 * self::MARGIN;
        $size = 72;
        $lines = [];

        foreach ([72, 66, 60, 52] as $size) {
            $lines = $this->wrap($card->headline, $bold, $size, $width);

            if (count($lines) <= ($size > 60 ? 2 : 3)) {
                break;
            }
        }

        $lines = $this->clamp($this->balance($card->headline, $bold, $size, $width), 3, $bold, $size, $width);
        $summary = $this->clamp($this->balance($card->summary, $regular, 32, $width), 2, $regular, 32, $width);
        $leading = (int) round($size * 1.14);

        $height = ($card->eyebrow === '' ? 0 : 48) + count($lines) * $leading + ($summary === [] ? 0 : 18 + count($summary) * 44);
        $y = $top + max(0, intdiv($bottom - $top - $height, 2));

        if ($card->eyebrow !== '') {
            $x = (float) self::MARGIN;

            foreach (mb_str_split(mb_strtoupper($card->eyebrow)) as $letter) {
                $this->write($image, $letter, $bold, 22, (int) round($x), $y + 22, $accent);
                $x += $this->width($letter, $bold, 22) + 2.5;
            }

            $y += 48;
        }

        foreach ($lines as $line) {
            $this->write($image, $line, $bold, $size, self::MARGIN, $y + (int) round($size * 0.86), $ink);
            $y += $leading;
        }

        $y += 18;

        foreach ($summary as $line) {
            $this->write($image, $line, $regular, 32, self::MARGIN, $y + 30, $muted);
            $y += 44;
        }
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, string $font, int $size, int $width): array
    {
        $lines = [];
        $line = '';

        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $longer = $line === '' ? $word : "{$line} {$word}";

            if ($line !== '' && $this->width($longer, $font, $size) > $width) {
                $lines[] = $line;
                $longer = $word;
            }

            $line = $longer;
        }

        return $line === '' ? $lines : [...$lines, $line];
    }

    /**
     * Lines of about the same length, so no word is left alone at the end:
     * the narrowest width that doesn't add a line.
     *
     * @return list<string>
     */
    private function balance(string $text, string $font, int $size, int $width): array
    {
        $lines = $this->wrap($text, $font, $size, $width);

        for ($narrower = $width - 40; $narrower >= $width / 2; $narrower -= 40) {
            $next = $this->wrap($text, $font, $size, $narrower);

            if (count($next) > count($lines) || max([0, ...array_map(fn (string $line) => $this->width($line, $font, $size), $next)]) > $narrower) {
                break;
            }

            $lines = $next;
        }

        return $lines;
    }

    /**
     * At most so many lines, each inside the width, with "…" where text was cut.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function clamp(array $lines, int $most, string $font, int $size, int $width): array
    {
        $cut = count($lines) > $most;
        $lines = array_slice($lines, 0, $most);

        foreach ($lines as $i => $line) {
            $short = $cut && $i === $most - 1;

            if (! $short && $this->width($line, $font, $size) <= $width) {
                continue;
            }

            while ($line !== '' && $this->width("{$line}…", $font, $size) > $width) {
                $line = mb_substr($line, 0, -1);
            }

            $lines[$i] = rtrim($line, ' ,.;:').'…';
        }

        return $lines;
    }

    private function write(GdImage $image, string $text, string $font, int $size, int $x, int $y, string $colour): void
    {
        imagettftext($image, $size * 0.75, 0, $x, $y, $this->colour($image, $colour), $this->font($font), $this->plain($text));
    }

    private function width(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size * 0.75, 0, $this->font($font), $this->plain($text));

        return $box === false ? 0 : $box[2] - min(0, $box[0]);
    }

    /** GD decodes HTML entities; names are drawn as typed. */
    private function plain(string $text): string
    {
        return str_replace('&', '&amp;', $text);
    }

    private function font(string $name): string
    {
        return resource_path("share/fonts/{$name}.ttf");
    }

    private function colour(GdImage $image, string $hex): int
    {
        $n = (int) hexdec(ltrim($hex, '#'));

        return (int) imagecolorallocate($image, ($n >> 16) & 255, ($n >> 8) & 255, $n & 255);
    }

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function canvas(int $width, int $height): GdImage
    {
        return imagecreatetruecolor($width, $height) ?: throw new RuntimeException('Could not start the link preview image.');
    }

    /** The yard's logo, or null when there's none or it can't be read. */
    private function logo(?string $path): ?GdImage
    {
        if ($path === null || ! Files::disk()->exists($path)) {
            return null;
        }

        $bytes = (string) Files::disk()->get($path);
        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] * $size[1] > self::MAX_LOGO_PIXELS) {
            return null;
        }

        return @imagecreatefromstring($bytes) ?: null;
    }
}
