<?php
declare(strict_types=1);

require_once __DIR__ . '/creative-print-pdf.php';

function az_print_batch_pdf(array $plan)
{
    $assets = [];
    foreach ($plan['jobs'] as $job) {
        foreach (['outside', 'inside'] as $side) {
            $id = $job[$side];
            $assets[$id] ??= az_creative_asset($id, $job['owner']);
        }
    }
    return az_print_pdf_document($plan['width'], $plan['height'], 2 * $plan['sheets'], az_print_batch_pdf_pages($plan), $assets);
}

function az_print_batch_pdf_pages(array $plan): Generator
{
    for ($number = 1; $number <= $plan['sheets']; $number++) {
        $sheet = az_print_batch_sheet($plan, $number);
        foreach (['outside', 'inside'] as $side) {
            $images = [];
            $commands = '';
            foreach ($sheet['placements'] as $index => $slot) {
                $name = 'Card' . $index;
                $images[$name] = $plan['jobs'][$slot['job']][$side];
                if ($side === 'inside') $slot = az_print_batch_inside($slot, $plan['width']);
                $commands .= az_print_batch_pdf_card($sheet, $slot, $plan['height'], $name);
            }
            yield compact('images', 'commands');
        }
    }
}

function az_print_batch_pdf_card(array $sheet, array $slot, float $paperHeight, string $image): string
{
    $x = $slot['x'];
    $y = $paperHeight - $slot['y'] - $slot['h'];
    $matrix = match ($slot['angle']) {
        90 => [0, -1, 1, 0, $x, $y + $slot['h']],
        -90 => [0, 1, -1, 0, $x + $slot['w'], $y],
        default => [1, 0, 0, 1, $x, $y],
    };
    $transform = implode(' ', array_map('az_print_pdf_number', $matrix));
    $w = $sheet['cardWidth'];
    $h = $sheet['cardHeight'];
    // The approved 300 DPI JPEG is a centered landscape Letter sheet.
    // Clip its trim area before placing the artwork, preserving its physical size.
    $left = (792 - $w) / 2;
    $bottom = (612 - $h) / 2;
    return "q\n$transform cm\nq\n0 0 $w $h re W n\n792 0 0 612 -$left -$bottom cm\n/$image Do\nQ\n"
        . az_print_batch_pdf_marks($w, $h) . "Q\n";
}

function az_print_batch_pdf_marks(int $width, int $height): string
{
    $commands = "0.2 G 0.55 w [] 0 d\n";
    foreach ([[0, -1], [$width, 1]] as [$x, $dx]) {
        foreach ([[0, -1], [$height, 1]] as [$y, $dy]) {
            $commands .= ($x + 2 * $dx) . " $y m " . ($x + AZ_PRINT_BATCH_MARK * $dx) . " $y l\n";
            $commands .= "$x " . ($y + 2 * $dy) . " m $x " . ($y + AZ_PRINT_BATCH_MARK * $dy) . " l\n";
        }
    }
    $fold = $width / 2;
    return $commands . "S\n[2 1.4] 0 d\n$fold -2 m $fold -" . AZ_PRINT_BATCH_MARK . " l\n"
        . "$fold " . ($height + 2) . " m $fold " . ($height + AZ_PRINT_BATCH_MARK) . " l S\n";
}
