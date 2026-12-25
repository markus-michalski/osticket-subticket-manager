<?php

/**
 * Fails if the line coverage of a Clover report is below the target.
 *
 * Usage: php tests/coverage-check.php <clover.xml> <percent>
 */

declare(strict_types=1);

[, $file, $target] = $argv + [1 => 'coverage/clover.xml', 2 => '80'];

$report = is_file($file) ? @simplexml_load_file($file) : false;
if ($report === false) {
    fwrite(STDERR, "$file cannot be read. Is a coverage driver (PCOV or Xdebug) installed?\n");
    exit(1);
}

$metrics = $report->project->metrics;
$lines = (int)$metrics['statements'];
$covered = (int)$metrics['coveredstatements'];
if ($lines === 0) {
    fwrite(STDERR, "No lines in $file\n");
    exit(1);
}

// Rounded down, so that a figure below the target never looks like the target
$percent = intdiv(10000 * $covered, $lines) / 100;
printf("Line coverage: %.2f %% (%d of %d), target %s %%\n", $percent, $covered, $lines, $target);

exit($percent < (float)$target ? 1 : 0);
