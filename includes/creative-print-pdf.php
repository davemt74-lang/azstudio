<?php
declare(strict_types=1);

/** Package the approved JPEG sheets as the same duplex US Letter layout used by Card Builder. */
function az_print_pdf(array $sheets)
{
    $commands = "q\n792 0 0 612 0 0 cm\n/Card Do\nQ\n";
    return az_print_pdf_document(792, 612, 2, [
        ['images' => ['Card' => 'outside'], 'commands' => $commands],
        ['images' => ['Card' => 'inside'], 'commands' => $commands],
    ], $sheets);
}

function az_print_pdf_number(float $number): string
{
    return rtrim(rtrim(sprintf('%.4F', $number), '0'), '.');
}

/** Reuse each approved JPEG object across all pages that need it. */
function az_print_pdf_document(float $width, float $height, int $pageCount, iterable $pages, array $assets)
{
    $pdf = fopen('php://temp/maxmemory:2097152', 'w+b');
    if (!$pdf) throw new RuntimeException('Print PDF could not be opened.');
    $offsets = [0];
    $write = static function (string $text) use ($pdf): void {
        if (fwrite($pdf, $text) !== strlen($text)) throw new RuntimeException('Print PDF could not be written.');
    };
    $object = static function (int $number, string $text) use (&$offsets,$pdf,$write): void {
        $offsets[$number] = ftell($pdf);
        $write($number . " 0 obj\n" . $text . "\nendobj\n");
    };
    try {
        $write("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");
        $object(1, '<< /Type /Catalog /Pages 2 0 R /ViewerPreferences << /PrintScaling /None /Duplex /DuplexFlipShortEdge >> >>');
        $firstPage = count($assets) + 3;
        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) $kids[] = ($firstPage + $i * 2) . ' 0 R';
        $object(2, "<< /Type /Pages /Count $pageCount /Kids [" . implode(' ', $kids) . '] >>');

        $objects = [];
        foreach ($assets as $key => $asset) {
            $path = az_print_sheet_file($asset);
            $image = count($objects) + 3;
            $objects[$key] = $image;
            $length = (int)$asset['byte_count'];
            if (filesize($path) !== $length || !hash_equals($asset['checksum'], hash_file('sha256', $path))) {
                throw new AzHttpError(409, 'The approved print sheet could not be verified.', 'print_proof_changed');
            }
            $offsets[$image] = ftell($pdf);
            $write("$image 0 obj\n<< /Type /XObject /Subtype /Image /Width 3300 /Height 2550 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length $length >>\nstream\n");
            $file = fopen($path, 'rb');
            if (!$file) throw new RuntimeException('Print sheet could not be opened.');
            try {
                if (stream_copy_to_stream($file, $pdf) !== $length) throw new RuntimeException('Print sheet could not be copied.');
            } finally { fclose($file); }
            $write("\nendstream\nendobj\n");
        }
        $page = $firstPage;
        $size = az_print_pdf_number($width) . ' ' . az_print_pdf_number($height);
        foreach ($pages as $pageData) {
            $images = [];
            foreach ($pageData['images'] as $name => $key) $images[] = "/$name " . $objects[$key] . ' 0 R';
            $drawing = $page + 1;
            $object($page, "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $size] /Resources << /XObject << "
                . implode(' ', $images) . " >> >> /Contents $drawing 0 R >>");
            $commands = $pageData['commands'];
            $object($drawing, '<< /Length ' . strlen($commands) . " >>\nstream\n" . $commands . 'endstream');
            $page += 2;
        }
        if ($page !== $firstPage + $pageCount * 2) throw new RuntimeException('Print PDF page count changed.');
        $xref = ftell($pdf);
        $count = count($offsets);
        $write("xref\n0 $count\n0000000000 65535 f \n");
        foreach (array_slice($offsets, 1) as $offset) $write(sprintf("%010d 00000 n \n", $offset));
        $write("trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n");
        rewind($pdf);
        return $pdf;
    } catch (Throwable $error) {
        fclose($pdf);
        throw $error;
    }
}
