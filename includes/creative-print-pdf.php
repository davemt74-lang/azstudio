<?php
declare(strict_types=1);

/** Package the approved JPEG sheets as the same duplex US Letter layout used by Card Builder. */
function az_print_pdf(array $sheets)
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
        $object(2, '<< /Type /Pages /Count 2 /Kids [3 0 R 6 0 R] >>');
        $commands = "q\n792 0 0 612 0 0 cm\n/Card Do\nQ\n";
        foreach (['outside','inside'] as $side) {
            $asset = $sheets[$side];
            $path = az_print_sheet_file($asset);
            $length = (int)$asset['byte_count'];
            if (filesize($path) !== $length || !hash_equals($asset['checksum'], hash_file('sha256', $path))) {
                throw new AzHttpError(409, 'The approved print sheet could not be verified.', 'print_proof_changed');
            }
            $page = $side === 'outside' ? 3 : 6;
            $drawing = $page + 1;
            $image = $page + 2;
            $object($page, "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 792 612] /Resources << /XObject << /Card $image 0 R >> >> /Contents $drawing 0 R >>");
            $object($drawing, '<< /Length ' . strlen($commands) . " >>\nstream\n" . $commands . 'endstream');
            $offsets[$image] = ftell($pdf);
            $write("$image 0 obj\n<< /Type /XObject /Subtype /Image /Width 3300 /Height 2550 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length $length >>\nstream\n");
            $file = fopen($path, 'rb');
            if (!$file) throw new RuntimeException('Print sheet could not be opened.');
            try {
                if (stream_copy_to_stream($file, $pdf) !== $length) throw new RuntimeException('Print sheet could not be copied.');
            } finally { fclose($file); }
            $write("\nendstream\nendobj\n");
        }
        $xref = ftell($pdf);
        $write("xref\n0 9\n0000000000 65535 f \n");
        foreach (array_slice($offsets, 1) as $offset) $write(sprintf("%010d 00000 n \n", $offset));
        $write("trailer\n<< /Size 9 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n");
        rewind($pdf);
        return $pdf;
    } catch (Throwable $error) {
        fclose($pdf);
        throw $error;
    }
}
