<?php

namespace ElgiborSolution\Attachments\Tests\Fixtures;

/** Tiny files whose content finfo recognizes. */
final class Files
{
    public static function pdf(int $padTo = 0): string
    {
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

        return $padTo > strlen($pdf) ? $pdf.str_repeat('%', $padTo - strlen($pdf)) : $pdf;
    }

    /** A PNG header declaring $width x $height (pixel data is not needed by getimagesize/finfo). */
    public static function png(int $width = 2, int $height = 2): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress(str_repeat("\0", 1 + 3 * min($width, 4))))
            .$chunk('IEND', '');
    }

    public static function svg(): string
    {
        return '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';
    }

    public static function html(): string
    {
        return "<!DOCTYPE html>\n<html><head><script>alert(1)</script></head><body>x</body></html>\n";
    }

    public static function exe(): string
    {
        return 'MZ'.str_repeat("\x90", 58).pack('V', 64)."PE\0\0".str_repeat("\0", 200);
    }

    public static function php(): string
    {
        return "<?php system(\$_GET['c']); ?>\n";
    }

    /** Write $content to a temp file; returns its path. */
    public static function temp(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'att-test');
        file_put_contents($path, $content);

        return $path;
    }
}
