<?php

namespace App\Services;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Support\Collection;

/**
 * Creates A4 sheets containing compact asset stickers.
 */
class AssetStickerPdfService
{
    private const PAGE_WIDTH = 595;

    private const PAGE_HEIGHT = 842;

    // Keep a printer-safe outer margin while placing stickers edge-to-edge inside the sheet.
    private const MARGIN = 18;

    private const GAP = 0;

    private const COLUMNS = 3;

    private const ROWS = 11;

    private const LABEL_HEIGHT = (self::PAGE_HEIGHT - (self::MARGIN * 2)) / self::ROWS;

    // The largest an asset name is printed. Longer names step down from here until they fit.
    private const NAME_MAX_SIZE = 16;

    // Below this size a single long word is broken over two lines instead of shrinking the whole name further.
    private const NAME_WORD_BREAK_SIZE = 7;

    private const NAME_LINE_HEIGHT = 1.05;

    // Width of the characters from space (32) to tilde (126) in Helvetica, in thousandths of the font size.
    private const HELVETICA_WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 222, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    private array $pages = [];

    private array $commands = [];

    /** @param ?callable(int): void $progress told how many stickers are done after each page */
    public function render(Collection|array $assets, ?callable $progress = null): string
    {
        $this->pages = [];
        $this->commands = [];
        $assets = collect($assets)->values();

        foreach ($assets->chunk(self::COLUMNS * self::ROWS) as $pageAssets) {
            $this->startPage();
            foreach ($pageAssets->values() as $index => $asset) {
                $this->sticker($asset, $index);
            }
            $this->finishPage();
            if ($progress) {
                $progress(min($assets->count(), count($this->pages) * self::COLUMNS * self::ROWS));
            }
        }

        if ($this->pages === []) {
            $this->startPage();
            $this->finishPage();
        }

        return $this->pdf($this->pages);
    }

    private function startPage(): void
    {
        $this->commands = [];
    }

    private function finishPage(): void
    {
        // Packed page by page: a thousand stickers took 18 MB, too much for mobile data and for the server's memory.
        $this->pages[] = gzcompress("q\n".implode("\n", $this->commands)."\nQ\n");
    }

    private function sticker($asset, int $index): void
    {
        $labelWidth = (self::PAGE_WIDTH - (self::MARGIN * 2) - self::GAP) / self::COLUMNS;
        $column = $index % self::COLUMNS;
        $row = intdiv($index, self::COLUMNS);
        $x = self::MARGIN + ($column * ($labelWidth + self::GAP));
        $top = self::MARGIN + ($row * (self::LABEL_HEIGHT + self::GAP));
        $y = self::PAGE_HEIGHT - $top - self::LABEL_HEIGHT;
        $footerHeight = self::LABEL_HEIGHT * 0.27;
        $contentTop = $y + self::LABEL_HEIGHT - 11;
        $textX = $x + 38;
        $artSize = self::LABEL_HEIGHT * 0.36;
        // No box is printed around the QR; it just fills the space above the footer, as large as the label allows.
        $qrSize = self::LABEL_HEIGHT - $footerHeight - 4;
        $qrX = $x + $labelWidth - $qrSize - 4;
        $textWidth = $qrX - $textX - 6;

        $this->fillRect($x, $y, $labelWidth, self::LABEL_HEIGHT, [1, 1, 1]);
        $this->strokeRect($x, $y, $labelWidth, self::LABEL_HEIGHT, [0.02, 0.02, 0.02], 1.2);
        $this->line($x, $y + $footerHeight, $x + $labelWidth, $y + $footerHeight, [0.02, 0.02, 0.02], 1.2);

        $artX = $x + (($textX - $x - $artSize) / 2);
        $artY = $y + $footerHeight + ((self::LABEL_HEIGHT - $footerHeight - $artSize) / 2);
        $this->image('Cat', $artX, $artY, $artSize, $artSize);

        $name = $this->clean($asset->name ?? null) ?: 'Unnamed Asset';
        $tag = $this->clean($asset->asset_tag ?? null) ?: 'No Asset Tag';
        $tagY = $y + $footerHeight + 7;
        $hasQr = filled($asset->public_image_url ?? null);
        $this->text('ASSET NAME:', $textX, $contentTop, 7.6, true, [0.02, 0.02, 0.02]);
        // The name gets all the space between its label and the tag line, and the QR space too when there is no QR.
        $this->name($name, $textX, $contentTop - 2.5, $tagY + 7, $hasQr ? $textWidth : $x + $labelWidth - $textX - 6);

        $this->text('ASSET TAG:', $textX, $tagY, 7.3, true, [0.02, 0.02, 0.02]);
        $tagValueX = $textX + 51;
        $tagTextWidth = max(1, $qrX - $tagValueX - 6);
        $tagFontSize = min(7.3, $tagTextWidth / (max(1, strlen($tag)) * 0.58));
        $this->text($tag, $tagValueX, $tagY, $tagFontSize, false, [0.02, 0.02, 0.02]);

        $qrY = $y + $footerHeight + ((self::LABEL_HEIGHT - $footerHeight - $qrSize) / 2);
        if ($hasQr) {
            $this->qrCode((string) $asset->public_image_url, $qrX, $qrY, $qrSize);
        }

        $this->centerText('PROPERTY OF THE CAT CLINIC', $x + ($labelWidth / 2), $y + 6, 8.3, true, [0.02, 0.02, 0.02]);
    }

    /** Prints the name as large as it fits between $top and $bottom, in the middle of that space. */
    private function name(string $name, float $x, float $top, float $bottom, float $width): void
    {
        $name = $this->printable($name);
        $size = self::NAME_MAX_SIZE;
        // The last line needs its full height, from the top of the capitals to the tails of letters like g, plus some
        // space above and below the name that grows with its size.
        $height = fn (array $lines, float $size) => $size * ((count($lines) - 1) * self::NAME_LINE_HEIGHT + 1.15);
        while (($lines = $this->wrap($name, $width, $size)) === null || $height($lines, $size) > $top - $bottom) {
            $size -= 0.1;
        }

        $y = $top - (($top - $bottom - $height($lines, $size)) / 2) - ($size * 0.83);
        foreach ($lines as $line) {
            $this->text($line, $x, $y, $size, false, [0.02, 0.02, 0.02]);
            $y -= $size * self::NAME_LINE_HEIGHT;
        }
    }

    private function qrCode(string $value, float $x, float $y, float $size): void
    {
        $matrix = Encoder::encode($value, ErrorCorrectionLevel::M())->getMatrix();
        // The white label around the code is its quiet zone, so only one blank module is kept inside the square.
        $quietZone = 1;
        $moduleCount = $matrix->getWidth() + ($quietZone * 2);
        $moduleSize = $size / $moduleCount;
        $path = [];

        for ($row = 0; $row < $matrix->getHeight(); $row++) {
            for ($column = 0; $column < $matrix->getWidth(); $column++) {
                if ($matrix->get($column, $row) !== 1) {
                    continue;
                }
                // Dark modules beside each other are one bar.
                $length = 1;
                while ($column + $length < $matrix->getWidth() && $matrix->get($column + $length, $row) === 1) {
                    $length++;
                }

                $moduleX = $x + (($column + $quietZone) * $moduleSize);
                $moduleY = $y + $size - (($row + $quietZone + 1) * $moduleSize);
                $path[] = sprintf('%.3f %.3f %.3f %.3f re', $moduleX, $moduleY, $moduleSize * $length, $moduleSize);
                $column += $length;
            }
        }

        $this->commands[] = "0 0 0 rg\n".implode("\n", $path)."\nf";
    }

    private function image(string $name, float $x, float $y, float $width, float $height): void
    {
        $this->commands[] = sprintf('q %.2f 0 0 %.2f %.2f %.2f cm /%s Do Q', $width, $height, $x, $y, $name);
    }

    private function text(string $value, float $x, float $y, float $size, bool $bold = false, array $color = [0, 0, 0]): void
    {
        $font = $bold ? '/F2' : '/F1';
        $this->commands[] = sprintf('%.3f %.3f %.3f rg BT %s %.2f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET', ...array_merge($color, [$font, $size, $x, $y, $this->escape($value)]));
    }

    private function centerText(string $value, float $centerX, float $y, float $size, bool $bold, array $color): void
    {
        $width = strlen($value) * $size * 0.54;
        $this->text($value, $centerX - ($width / 2), $y, $size, $bold, $color);
    }

    private function line(float $x1, float $y1, float $x2, float $y2, array $color, float $weight): void
    {
        $this->commands[] = sprintf('%.3f %.3f %.3f RG %.2f w %.2f %.2f m %.2f %.2f l S', ...array_merge($color, [$weight, $x1, $y1, $x2, $y2]));
    }

    private function strokeRect(float $x, float $y, float $width, float $height, array $color, float $weight): void
    {
        $this->commands[] = sprintf('%.3f %.3f %.3f RG %.2f w %.2f %.2f %.2f %.2f re S', ...array_merge($color, [$weight, $x, $y, $width, $height]));
    }

    private function fillRect(float $x, float $y, float $width, float $height, array $color): void
    {
        $this->commands[] = sprintf('%.3f %.3f %.3f rg %.2f %.2f %.2f %.2f re f', ...array_merge($color, [$x, $y, $width, $height]));
    }

    /** The lines the text takes at this size, or null when a word is too wide and the text can still be smaller. */
    private function wrap(string $value, float $width, float $size): ?array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/', trim($value)) ?: [] as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;
            if ($this->width($candidate, $size) <= $width) {
                $line = $candidate;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            while ($this->width($word, $size) > $width) {
                if ($size > self::NAME_WORD_BREAK_SIZE) {
                    return null;
                }
                $fits = strlen($word) - 1;
                while ($fits > 1 && $this->width(substr($word, 0, $fits), $size) > $width) {
                    $fits--;
                }
                $lines[] = substr($word, 0, $fits);
                $word = substr($word, $fits);
            }
            $line = $word;
        }
        $lines[] = $line;

        return $lines;
    }

    private function width(string $value, float $size): float
    {
        $width = 0;
        foreach (str_split($value) as $character) {
            $width += self::HELVETICA_WIDTHS[ord($character) - 32] ?? 1015;
        }

        return $width * $size / 1000;
    }

    private function clean($value): string
    {
        return trim((string) ($value ?? ''));
    }

    /** The text in the characters the PDF fonts have. */
    private function printable(string $text): string
    {
        return iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $this->printable($text));
    }

    private function pdf(array $pages): string
    {
        $count = count($pages);
        $fontRegular = 3 + ($count * 2);
        $fontBold = $fontRegular + 1;
        $logoObject = $fontBold + 1;
        $catImage = $this->stickerCatJpeg();
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];

        foreach ($pages as $index => $page) {
            $pageObject = 3 + ($index * 2);
            $contentObject = $pageObject + 1;
            $kids[] = $pageObject.' 0 R';
            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 '.$fontRegular.' 0 R /F2 '.$fontBold.' 0 R >> /XObject << /Cat '.$logoObject.' 0 R >> >> /Contents '.$contentObject.' 0 R >>';
            $objects[$contentObject] = '<< /Length '.strlen($page)." /Filter /FlateDecode >>\nstream\n".$page."\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
        $objects[$fontRegular] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[$fontBold] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $objects[$logoObject] = '<< /Type /XObject /Subtype /Image /Width '.$catImage[1].' /Height '.$catImage[2].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($catImage[0]).">>\nstream\n".$catImage[0]."\nendstream";

        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$i] ?? 0)."\n";
        }

        return $pdf."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    /** @return array{string, int, int} */
    private function stickerCatJpeg(): array
    {
        $path = resource_path('js/Assets/kiki_asset_sticker.png');
        if (! extension_loaded('gd') || ! is_file($path)) {
            return [base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//9k=') ?: '', 1, 1];
        }
        $source = @imagecreatefrompng($path);
        if (! $source) {
            return ['', 1, 1];
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $flat = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($flat, 255, 255, 255);
        imagefill($flat, 0, 0, $background);
        imagealphablending($flat, true);
        imagecopy($flat, $source, 0, 0, 0, 0, $width, $height);
        ob_start();
        imagejpeg($flat, null, 88);
        $jpeg = ob_get_clean() ?: '';
        imagedestroy($flat);
        imagedestroy($source);

        return [$jpeg, $width, $height];
    }
}
