<?php
declare(strict_types=1);

// All dimensions are points, in landscape orientation.
const AZ_PRINT_BATCH_PAPERS = [
    'letter' => ['US Letter', 792, 612],
    'legal' => ['US Legal', 1008, 612],
    'a4' => ['A4', 841.89, 595.28],
    'tabloid' => ['Tabloid', 1224, 792],
    'a3' => ['A3', 1190.55, 841.89],
    'super-b' => ['Super B', 1368, 936],
];
const AZ_PRINT_BATCH_GUTTER = 18;
const AZ_PRINT_BATCH_MARK = 8;

function az_print_batch_plan(array $jobs, string $paper, int $limit): array
{
    [$paperName, $width, $height] = AZ_PRINT_BATCH_PAPERS[$paper];
    $inset = 18 + AZ_PRINT_BATCH_MARK;
    $groups = [];
    $sheets = 0;
    $copies = 0;
    foreach (['4x6' => [576, 432], '5x7' => [720, 504]] as $size => [$cardWidth, $cardHeight]) {
        $runs = [];
        $groupCopies = 0;
        foreach ($jobs as $index => $job) {
            if ($job['size'] !== $size) continue;
            $runs[] = ['job' => $index, 'offset' => $groupCopies, 'quantity' => $job['quantity']];
            $groupCopies += $job['quantity'];
        }
        if (!$runs) continue;
        $best = ['capacity' => 0];
        foreach ([0, 90] as $angle) {
            [$slotWidth, $slotHeight] = $angle ? [$cardHeight, $cardWidth] : [$cardWidth, $cardHeight];
            $columns = max(0, (int)floor(($width - 2 * $inset + AZ_PRINT_BATCH_GUTTER) / ($slotWidth + AZ_PRINT_BATCH_GUTTER)));
            $rows = max(0, (int)floor(($height - 2 * $inset + AZ_PRINT_BATCH_GUTTER) / ($slotHeight + AZ_PRINT_BATCH_GUTTER)));
            $capacity = min($limit, $columns * $rows);
            if ($capacity > $best['capacity']) {
                $best = compact('capacity', 'columns', 'angle', 'slotWidth', 'slotHeight');
            }
        }
        if (!$best['capacity']) throw new AzHttpError(400, 'A selected card size needs larger paper.', 'print_paper_too_small');
        $sheetCount = (int)ceil($groupCopies / $best['capacity']);
        $groups[] = $best + compact('size', 'cardWidth', 'cardHeight', 'runs', 'groupCopies', 'sheetCount')
            + ['firstSheet' => $sheets + 1];
        $sheets += $sheetCount;
        $copies += $groupCopies;
    }
    return compact('paper', 'paperName', 'width', 'height', 'limit', 'jobs', 'groups', 'sheets', 'copies');
}

function az_print_batch_sheet(array $plan, int $number): array
{
    foreach ($plan['groups'] as $group) {
        if ($number < $group['firstSheet'] || $number >= $group['firstSheet'] + $group['sheetCount']) continue;
        $first = ($number - $group['firstSheet']) * $group['capacity'];
        $count = min($group['capacity'], $group['groupCopies'] - $first);
        $columns = min($count, $group['columns']);
        $rows = (int)ceil($count / $columns);
        $w = $group['slotWidth'];
        $h = $group['slotHeight'];
        $top = ($plan['height'] - $rows * $h - ($rows - 1) * AZ_PRINT_BATCH_GUTTER) / 2;
        $placements = [];
        foreach ($group['runs'] as $run) {
            $end = min($first + $count, $run['offset'] + $run['quantity']);
            for ($copy = max($first, $run['offset']); $copy < $end; $copy++) {
                $slot = $copy - $first;
                $row = intdiv($slot, $columns);
                $inRow = min($columns, $count - $row * $columns);
                $left = ($plan['width'] - $inRow * $w - ($inRow - 1) * AZ_PRINT_BATCH_GUTTER) / 2;
                $placements[] = ['job' => $run['job'], 'x' => $left + ($slot % $columns) * ($w + AZ_PRINT_BATCH_GUTTER),
                    'y' => $top + $row * ($h + AZ_PRINT_BATCH_GUTTER), 'w' => $w, 'h' => $h, 'angle' => $group['angle']];
            }
        }
        return ['cardWidth' => $group['cardWidth'], 'cardHeight' => $group['cardHeight'], 'placements' => $placements];
    }
    throw new OutOfBoundsException('Print sheet unavailable.');
}

function az_print_batch_inside(array $placement, float $paperWidth): array
{
    // Landscape short-edge duplex reflects the position left to right.
    $placement['x'] = $paperWidth - $placement['x'] - $placement['w'];
    $placement['angle'] = -$placement['angle'];
    return $placement;
}

function az_print_batch_sheet_ranges(array $plan): array
{
    $ranges = [];
    foreach ($plan['groups'] as $group) {
        foreach ($group['runs'] as $run) {
            $ranges[$run['job']] = [
                $group['firstSheet'] + intdiv($run['offset'], $group['capacity']),
                $group['firstSheet'] + intdiv($run['offset'] + $run['quantity'] - 1, $group['capacity']),
            ];
        }
    }
    return $ranges;
}
