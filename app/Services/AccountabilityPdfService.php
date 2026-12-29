<?php

namespace App\Services;

use App\Support\AcknowledgmentText;
use Illuminate\Support\Collection;

/**
 * Builds the staff accountability form using the project's existing, dependency-free PDF writer.
 * Coordinates use PDF points on US Letter pages (612 x 792).
 */
class AccountabilityPdfService
{
    private const PAGE_WIDTH = 612;

    private const LEFT = 72;

    private const RIGHT = 540;

    private const BLUE = [54 / 255, 95 / 255, 145 / 255];

    private const HEADING_BLUE = [79 / 255, 129 / 255, 189 / 255];

    private const GRID = [0.25, 0.25, 0.25];

    private array $pages = [];

    private array $commands = [];

    private float $y = 0;

    /** The employee's open asset_assignments rows for the listed assets, keyed by asset id. */
    private Collection $assignments;

    /**
     * @param  Collection|null  $assignments  the employee's open asset_assignments rows keyed by asset id.
     *                                         Date issued is the earliest assigned_at among the listed assets,
     *                                         and each row shows its acknowledgment.
     */
    public function render($user, $personalAssets, $sharedAssets, ?Collection $assignments = null): string
    {
        $this->pages = [];
        $this->commands = [];
        $listedIds = array_flip(collect($personalAssets)->merge($sharedAssets)->pluck('id')->filter()->all());
        // A plain collection filtered on its keys: Eloquent's only() would match model ids instead.
        $this->assignments = collect($assignments ?? [])->filter(fn ($row, $assetId) => isset($listedIds[$assetId]));
        $this->startPage();
        $this->employeeInformation($user);

        $this->assetSection('Individual Accountability', $personalAssets);
        $this->assetSection('Shared Accountability', $sharedAssets);
        if (collect($personalAssets)->isEmpty() && collect($sharedAssets)->isEmpty()) {
            $this->y -= 10;
            $this->text('No assets listed.', self::LEFT, $this->y, 11, false, [0.08, 0.08, 0.08]);
            $this->y -= 10;
        }
        $this->acknowledgment();

        $this->finishPage();

        return $this->pdf($this->pages);
    }

    private function startPage(): void
    {
        $this->commands = [];
        $this->y = 684;
        $logoWidth = 68.65;
        $logoHeight = 70.55;
        $this->commands[] = sprintf('q %.2f 0 0 %.2f %.2f 704 cm /Logo Do Q', $logoWidth, $logoHeight, (self::PAGE_WIDTH - $logoWidth) / 2);
        $this->centered('Asset Accountability Form', $this->y, 14, true, self::BLUE);
        $this->y -= 30;
    }

    private function newPage(): void
    {
        $this->finishPage();
        $this->commands = [];
        $this->y = 720;
    }

    private function employeeInformation($user): void
    {
        $this->sectionHeading('Employee Information');
        $this->informationLine('Name:', $this->clean($user->name ?? null));
        $this->informationLine('Department:', $this->clean($user->department?->name ?? $user->department ?? null));
        $this->informationLine('Branch:', $this->clean($user->branch?->name ?? $user->branches?->first()?->name ?? null));
        $this->informationLine('Date:', '');
        $this->y -= 10;
    }

    private function informationLine(string $label, string $value): void
    {
        $availableWidth = self::RIGHT - self::LEFT - strlen($label) * 11 * 0.52 - 8;
        $labelEnd = self::LEFT + strlen($label) * 11 * 0.52 + 4;
        $this->text($label, self::LEFT, $this->y, 11, false, [0.08, 0.08, 0.08]);

        $lines = $this->wrap($value, $availableWidth, 11);
        $lineY = $this->y;
        foreach ($lines as $line) {
            $this->text($line, $labelEnd, $lineY, 11, false, [0.08, 0.08, 0.08]);
            $lineY -= 12;
        }
        $this->y -= max(18, count($lines) * 12);
    }

    /** A section without assets is left out, heading included. */
    private function assetSection(string $title, $assets): void
    {
        $assets = collect($assets)->values();
        if ($assets->isEmpty()) {
            return;
        }
        $this->ensureSpace(64);
        $this->sectionHeading($title);
        // Match the supplied DOCX's 1830/1665/1830/1305/2909 twip column grid.
        $widths = [91.5, 83.25, 91.5, 65.25, 145.45];
        $headers = ['Item', 'Tag', 'Serial Number', 'Condition', 'Remarks'];
        $this->tableHeader($widths, $headers);
        $rows = $assets->map(fn ($asset) => [
                $this->clean($asset->name ?? null),
                $this->clean($asset->asset_tag ?? null),
                $this->clean(($asset->serial_no ?: null) ?: ($asset->model_no ?: null)),
                $this->clean($asset->condition ?? null),
                AcknowledgmentText::remarksWith($asset->remarks ?? null, $this->assignments->get($asset->id ?? null)),
            ])->all();
        foreach ($rows as $row) {
            $wrapped = [];
            foreach ($row as $index => $value) {
                $wrapped[] = $this->wrap($value, $widths[$index] - 8, 11);
            }
            $totalLines = max(1, ...array_map('count', $wrapped));
            $offset = 0;
            while ($offset < $totalLines) {
                $remainingLines = $totalLines - $offset;
                $lineCount = min(43, $remainingLines);
                $height = max(15, $lineCount * 12 + 3);
                if ($this->y - $height < 72) {
                    $this->newPage();
                    $this->sectionHeading($title.' (continued)');
                    $this->tableHeader($widths, $headers);
                }
                $x = self::LEFT;
                foreach ($widths as $i => $width) {
                    $this->fillRect($x, $this->y - $height, $width, $height, [1, 1, 1]);
                    $this->strokeRect($x, $this->y - $height, $width, $height, self::GRID, 0.55);
                    $lineY = $this->y - 11;
                    $cellLines = array_slice($wrapped[$i], $offset, $lineCount);
                    foreach ($cellLines as $line) {
                        $this->text($line, $x + 4, $lineY, 11, false, [0.08, 0.08, 0.08]);
                        $lineY -= 12;
                    }
                    $x += $width;
                }
                $this->y -= $height;
                $offset += $lineCount;
            }
        }
        $this->y -= 10;
    }

    private function sectionHeading(string $title): void
    {
        $this->y -= 10;
        $this->text($title, self::LEFT, $this->y, 13, true, self::HEADING_BLUE);
        $this->y -= 18;
    }

    private function tableHeader(array $widths, array $labels): void
    {
        $height = 15;
        $x = self::LEFT;
        foreach ($widths as $index => $width) {
            $this->strokeRect($x, $this->y - $height, $width, $height, self::GRID, 0.5);
            $lines = $this->wrap($labels[$index], $width - 8, 11);
            $lineY = $this->y - 11;
            foreach ($lines as $line) {
                $this->text($line, $x + 4, $lineY, 11, false, [0.08, 0.08, 0.08]);
                $lineY -= 12;
            }
            $x += $width;
        }
        $this->y -= $height;
    }

    private function paragraph(string $value, float $x, float $size, float $width, float $leading, array $color): void
    {
        foreach ($this->wrap($value, $width, $size) as $line) {
            $this->text($line, $x, $this->y, $size, false, $color);
            $this->y -= $leading;
        }
    }

    private function acknowledgment(): void
    {
        // Keep the acknowledgment after every asset row. Move it to a fresh page only
        // when the final table page cannot fit the complete statement and signatures.
        $this->ensureSpace(160);
        $this->y -= 16;
        $this->sectionHeading('Acknowledgment');
        $statement = 'I acknowledge that the above asset(s) are assigned to me and I am responsible for their safekeeping and proper use. I understand that I must report any loss, damage, or transfer of the asset(s) to the IT Department immediately. Upon separation from the company or reassignment, I will return the asset(s) in good condition, subject to final inspection.';
        $this->paragraph($statement, self::LEFT, 11, self::RIGHT - self::LEFT, 14, [0.08, 0.08, 0.08]);
        $this->y -= 12;

        $this->signatureLine('Employee Signature:');
        $this->signatureLine('IT Dept. Representative:');
    }

    private function signatureLine(string $label): void
    {
        $size = 11;
        $this->text($label, self::LEFT, $this->y, $size, false, [0.08, 0.08, 0.08]);
        $labelEnd = self::LEFT + strlen($label) * $size * 0.52 + 6;
        $this->line($labelEnd, $this->y - 2, 388, $this->y - 2, [0.08, 0.08, 0.08], 0.55);
        $this->text('Date:', 405, $this->y, $size, false, [0.08, 0.08, 0.08]);
        $this->line(437, $this->y - 2, self::RIGHT, $this->y - 2, [0.08, 0.08, 0.08], 0.55);
        $this->y -= 24;
    }

    private function ensureSpace(float $needed): void
    {
        if ($this->y - $needed < 72) {
            $this->newPage();
        }
    }

    private function finishPage(): void
    {
        $this->pages[] = $this->commands;
    }

    private function wrap(string $text, float $width, float $size): array
    {
        // The built-in Helvetica fonts are single-byte; transliterate before measuring
        // so a UTF-8 character is never split between wrapped lines.
        $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return [''];
        }
        $max = max(1, (int) floor($width / ($size * 0.53)));
        $words = preg_split('/\s+/u', $text) ?: [$text];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            while (strlen($word) > $max) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $lines[] = substr($word, 0, $max);
                $word = substr($word, $max);
            }
            $candidate = $line === '' ? $word : $line.' '.$word;
            if (strlen($candidate) > $max && $line !== '') {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines ?: [''];
    }

    private function clean($value): string
    {
        return trim((string) ($value ?? ''));
    }

    private function centered(string $value, float $y, float $size, bool $bold = false, array $color = [0, 0, 0]): void
    {
        $this->text($value, (self::PAGE_WIDTH - strlen($value) * $size * 0.52) / 2, $y, $size, $bold, $color);
    }

    private function text(string $value, float $x, float $y, float $size, bool $bold = false, array $color = [0, 0, 0], float $spacing = 0): void
    {
        $value = $this->escape($value);
        $this->commands[] = sprintf('%.3f %.3f %.3f rg', ...$color);
        $this->commands[] = sprintf('BT %s %.2f Tf %.2f Tc 1 0 0 1 %.2f %.2f Tm (%s) Tj ET', $bold ? '/F2' : '/F1', $size, $spacing, $x, $y, $value);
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

    private function escape(string $text): string
    {
        $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $text);
    }

    private function pdf(array $pages): string
    {
        $count = count($pages);
        $fontRegular = 3 + ($count * 2);
        $fontBold = $fontRegular + 1;
        $logoObject = $fontBold + 1;
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $logo = $this->templateLogoJpeg();
        $kids = [];
        foreach ($pages as $i => $page) {
            $pageObject = 3 + ($i * 2);
            $contentObject = $pageObject + 1;
            $kids[] = $pageObject.' 0 R';
            $stream = "q\n".implode("\n", $page)."\nQ\n";
            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 '.$fontRegular.' 0 R /F2 '.$fontBold.' 0 R >> /XObject << /Logo '.$logoObject.' 0 R >> >> /Contents '.$contentObject.' 0 R >>';
            $objects[$contentObject] = '<< /Length '.strlen($stream).">>\nstream\n".$stream.'endstream';
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
        $objects[$fontRegular] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[$fontBold] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $objects[$logoObject] = '<< /Type /XObject /Subtype /Image /Width '.$logo[1].' /Height '.$logo[2].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($logo[0]).">>\nstream\n".$logo[0]."\nendstream";
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$i] ?? 0)."\n";
        }

        return $pdf."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }


    /** @return array{string, int, int} JPEG bytes, width and height */
    private function templateLogoJpeg(): array
    {
        $path = resource_path('js/Assets/project_brave_accountability_cat.png');
        if (! extension_loaded('gd') || ! is_file($path)) {
            return [base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EAF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxB//9k=') ?: '', 1, 1];
        }

        $source = @imagecreatefrompng($path);
        if (! $source) {
            return [base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EAF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxB//9k=') ?: '', 1, 1];
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $flat = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($flat, 255, 255, 255);
        imagefill($flat, 0, 0, $white);
        imagecopy($flat, $source, 0, 0, 0, 0, $width, $height);
        ob_start();
        imagejpeg($flat, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($source);
        imagedestroy($flat);

        return [$jpeg === false ? '' : $jpeg, $width, $height];
    }

    /** @return array{string, int, int} JPEG bytes, width and height */
    public function logoJpeg(): array
    {
        $path = resource_path('js/Assets/tcc_logo.png');
        if (! extension_loaded('gd')) {
            return [base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EAF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxB//9k=') ?: '', 1, 1];
        }
        $source = is_file($path) ? @imagecreatefrompng($path) : false;
        $width = $source ? imagesx($source) : 1;
        $height = $source ? imagesy($source) : 1;
        $flat = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($flat, 255, 255, 255);
        imagefill($flat, 0, 0, $white);
        if ($source) {
            imagecopy($flat, $source, 0, 0, 0, 0, $width, $height);
        }
        ob_start();
        imagejpeg($flat, null, 88);
        $jpeg = ob_get_clean();
        if ($source) {
            imagedestroy($source);
        }
        imagedestroy($flat);

        return [$jpeg === false ? '' : $jpeg, $width, $height];
    }
}
