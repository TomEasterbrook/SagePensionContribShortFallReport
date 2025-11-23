<?php

require __DIR__ . '/vendor/autoload.php';

use Carbon\Carbon;
use function Laravel\Prompts\select;

function main() {
    $inputDir = __DIR__ . '/input';
    $outputDir = __DIR__ . '/output';

    if (!is_dir($inputDir)) {
        die("Error: input directory not found\n");
    }

    if (!is_dir($outputDir)) {
        mkdir($outputDir, 0755, true);
    }

    // Scan for year subdirectories
    $yearDirs = [];
    $dirs = glob($inputDir . '/*', GLOB_ONLYDIR);

    foreach ($dirs as $dir) {
        $dirName = basename($dir);
        if (preg_match('/^\d{4}-\d{2}$/', $dirName)) {
            $yearDirs[$dirName] = $dirName;
        }
    }

    if (empty($yearDirs)) {
        die("Error: no year folders found in input directory (expecting format like 2025-26)\n");
    }

    $selectedYear = select(
        'Which fiscal year would you like to process?',
        $yearDirs
    );

    $yearInputDir = $inputDir . '/' . $selectedYear;

    $outputType = select(
        'What type of output would you like?',
        ['individual' => 'Individual spreadsheets per employee', 'overall' => 'Overall spreadsheet with all employees']
    );

    $employees = processEmployeeData($yearInputDir, $selectedYear);

    // Create year-specific output directory
    $yearOutputDir = $outputDir . '/' . $selectedYear;
    if (!is_dir($yearOutputDir)) {
        mkdir($yearOutputDir, 0755, true);
    }

    if ($outputType === 'individual') {
        generateIndividualFiles($employees, $yearOutputDir, $selectedYear);
    } else {
        generateOverallFile($employees, $yearOutputDir, $selectedYear);
    }
}

function generateIndividualFiles($employees, $yearOutputDir, $selectedYear) {
    foreach ($employees as $id => $employee) {
        $name = $employee['name'];
        $safeFilename = preg_replace('/[^a-zA-Z0-9\-_\s]/', '', $id . ' - ' . $name);
        $safeFilename = trim($safeFilename);
        $outputFile = $yearOutputDir . '/' . $safeFilename . '.csv';

        $out = fopen($outputFile, 'w');

        writeIndividualFileHeader($out);

        ksort($employee['months']);

        $totalShortfall = 0;

        foreach ($employee['months'] as $month => $data) {
            writeEmployeeDataRow($out, $month, $data);
            $totalShortfall += $data['shortfall_amount'];
        }

        writeTotalShortfallRow($out, $totalShortfall, 7);

        fclose($out);
    }

    echo "Processing complete. Generated " . count($employees) . " employee files in output/$selectedYear/\n";
}

function generateOverallFile($employees, $yearOutputDir, $selectedYear) {
    $outputFile = $yearOutputDir . '/Overall Analysis.csv';
    $out = fopen($outputFile, 'w');

    writeOverallFileHeader($out);

    $overallShortfall = 0;

    foreach ($employees as $id => $employee) {
        $name = $employee['name'];
        ksort($employee['months']);

        foreach ($employee['months'] as $month => $data) {
            writeOverallDataRow($out, $id, $name, $month, $data);
            $overallShortfall += $data['shortfall_amount'];
        }
    }

    writeTotalShortfallRow($out, $overallShortfall, 9);

    fclose($out);

    echo "Processing complete. Generated overall analysis file with " . count($employees) . " employees in output/$selectedYear/\n";
}

function processEmployeeData($yearInputDir, $selectedYear) {
    $employees = [];
    $csvFiles = glob($yearInputDir . '/*.csv');

    if (empty($csvFiles)) {
        die("Error: no CSV files found in $yearInputDir\n");
    }

    foreach ($csvFiles as $csvFile) {
        $filename = basename($csvFile);

        // Validate that the file is in the correct fiscal year folder
        $dateFromJ1 = extractDateFromJ1($csvFile);
        $validation = validateDateAgainstFiscalYear($dateFromJ1, $selectedYear);

        if (!$validation['valid']) {
            echo "\nWarning: $filename - {$validation['message']}\n";
        }

        $month = extractMonth($filename, $selectedYear);

        $file = fopen($csvFile, 'r');

        if ($file === false) {
            echo "Warning: could not open $csvFile\n";
            continue;
        }

        while (($row = fgetcsv($file)) !== false) {
            // Only process rows that start with 'D'
            if (!isset($row[0]) || trim($row[0]) !== 'D') {
                continue;
            }

            // Column mapping for new format:
            // 0: Row type (D)
            // 1: Member Name
            // 2: NINO
            // 3: Alternate Ref
            // 4: Pensionable Pay
            // 5: (empty)
            // 6: Employer Contribution
            // 7: Member Contribution

            $memberName = trim($row[1] ?? '');
            $nino = trim($row[2] ?? '');
            $altRef = trim($row[3] ?? '');

            $id = ($nino !== '' && strtoupper($nino) !== 'N/A') ? $nino : $altRef;

            if (empty($id)) {
                continue;
            }

            $pensionablePay = parseNumber($row[4] ?? '');
            $employerContrib = parseNumber($row[6] ?? '');
            $memberContrib = parseNumber($row[7] ?? '');

            $totalContrib = $employerContrib + $memberContrib;

            if ($pensionablePay > 0) {
                $employerPct = ($employerContrib / $pensionablePay) * 100;
                $memberPct = ($memberContrib / $pensionablePay) * 100;
                $totalPct = $employerPct + $memberPct;
                $shortfallPct = max(0, 8 - $totalPct);
                $shortfallAmount = ($pensionablePay * $shortfallPct) / 100;
            } else {
                $employerPct = 0;
                $memberPct = 0;
                $totalPct = 0;
                $shortfallPct = 0;
                $shortfallAmount = 0;
            }

            if (!isset($employees[$id])) {
                $employees[$id] = [
                    'name' => $memberName,
                    'months' => []
                ];
            }

            if ($memberName !== '' && $employees[$id]['name'] === '') {
                $employees[$id]['name'] = $memberName;
            }

            $employees[$id]['months'][$month] = [
                'pensionable_pay' => $pensionablePay,
                'employer_contrib' => $employerContrib,
                'member_contrib' => $memberContrib,
                'employer_pct' => $employerPct,
                'member_pct' => $memberPct,
                'total_pct' => $totalPct,
                'shortfall_pct' => $shortfallPct,
                'shortfall_amount' => $shortfallAmount
            ];
        }

        fclose($file);
    }

    return $employees;
}

function parseFiscalYear($fiscalYear) {
    // Parse fiscal year (e.g., "2025-26" -> years 2025 and 2026)
    if (preg_match('/^(\d{2})(\d{2})-(\d{2})$/', $fiscalYear, $matches)) {
        $year1 = (int)($matches[1] . $matches[2]);
        $year2 = (int)($matches[1] . $matches[3]);
        return [$year1, $year2];
    }
    return null;
}

function formatCurrency($value) {
    return '£' . number_format($value, 2, '.', ',');
}

function formatPercentage($value) {
    return number_format($value, 2, '.', '');
}

function formatDataFields($data) {
    return [
        formatCurrency($data['pensionable_pay']),
        formatCurrency($data['employer_contrib']),
        formatCurrency($data['member_contrib']),
        formatPercentage($data['employer_pct']),
        formatPercentage($data['member_pct']),
        formatPercentage($data['total_pct']),
        formatPercentage($data['shortfall_pct']),
        formatCurrency($data['shortfall_amount'])
    ];
}

function writeCsvRow($fileHandle, array $data) {
    fputcsv($fileHandle, $data, ',', '"', '\\');
}

function writeIndividualFileHeader($fileHandle) {
    writeCsvRow($fileHandle, [
        'Month',
        'Pensionable Pay',
        'Employer Contribution',
        'Member Contribution',
        'Employer %',
        'Member %',
        'Total %',
        'Shortfall %',
        'Shortfall Amount'
    ]);
}

function writeOverallFileHeader($fileHandle) {
    writeCsvRow($fileHandle, [
        'Employee ID',
        'Employee Name',
        'Month',
        'Pensionable Pay',
        'Employer Contribution',
        'Member Contribution',
        'Employer %',
        'Member %',
        'Total %',
        'Shortfall %',
        'Shortfall Amount'
    ]);
}

function writeEmployeeDataRow($fileHandle, $month, $data) {
    writeCsvRow($fileHandle, array_merge([$month], formatDataFields($data)));
}

function writeOverallDataRow($fileHandle, $id, $name, $month, $data) {
    writeCsvRow($fileHandle, array_merge([$id, $name, $month], formatDataFields($data)));
}

function writeTotalShortfallRow($fileHandle, $totalShortfall, $emptyColumnCount) {
    $row = array_fill(0, $emptyColumnCount, '');
    $row[] = 'Total Shortfall:';
    $row[] = formatCurrency($totalShortfall);
    writeCsvRow($fileHandle, $row);
}

function extractMonth($filename, $fiscalYear) {
    // Tax month to calendar month mapping
    // Tax month 1 = April, 2 = May, ..., 12 = March
    $taxMonthToCalendar = [
        1 => '04',  // April
        2 => '05',  // May
        3 => '06',  // June
        4 => '07',  // July
        5 => '08',  // August
        6 => '09',  // September
        7 => '10',  // October
        8 => '11',  // November
        9 => '12',  // December
        10 => '01', // January
        11 => '02', // February
        12 => '03'  // March
    ];

    // Extract tax month from filename like "NESTContribsMth7"
    if (preg_match('/Mth(\d+)/i', $filename, $matches)) {
        $taxMonth = (int)$matches[1];

        if (!isset($taxMonthToCalendar[$taxMonth])) {
            return 'Unknown';
        }

        $calendarMonth = $taxMonthToCalendar[$taxMonth];

        $years = parseFiscalYear($fiscalYear);
        if ($years === null) {
            return 'Unknown';
        }

        list($year1, $year2) = $years;

        // Tax months 1-9 (April-December) are in the first year
        // Tax months 10-12 (January-March) are in the second year
        $year = ($taxMonth <= 9) ? $year1 : $year2;

        return $year . '-' . $calendarMonth;
    }

    return 'Unknown';
}

function parseNumber($value) {
    $value = trim($value);

    if ($value === '' || strtoupper($value) === 'N/A') {
        return 0;
    }

    $value = str_replace(['£', ',', '$'], '', $value);

    return (float) $value;
}

function extractDateFromJ1($csvFile) {
    $file = fopen($csvFile, 'r');

    if ($file === false) {
        return null;
    }

    // Read first row (header row)
    $row = fgetcsv($file);
    fclose($file);

    // Cell J1 is column index 9 (0-based)
    if ($row === false || !isset($row[9])) {
        return null;
    }

    $dateString = trim($row[9]);

    if (empty($dateString)) {
        return null;
    }

    try {
        // Try parsing dd/mm/yyyy format first
        $date = Carbon::createFromFormat('d/m/Y', $dateString);
        return $date;
    } catch (\Exception $e) {
        try {
            // Fallback to other common formats
            $date = Carbon::parse($dateString);
            return $date;
        } catch (\Exception $e) {
            return null;
        }
    }
}

function validateDateAgainstFiscalYear($date, $fiscalYear) {
    if ($date === null) {
        return ['valid' => false, 'message' => 'No valid date found in cell J1'];
    }

    $years = parseFiscalYear($fiscalYear);
    if ($years === null) {
        return ['valid' => false, 'message' => 'Invalid fiscal year format'];
    }

    list($year1, $year2) = $years;

    // Fiscal year runs from April 6th (year1) to April 5th (year2)
    $fiscalYearStart = Carbon::create($year1, 4, 6)->startOfDay();
    $fiscalYearEnd = Carbon::create($year2, 4, 5)->endOfDay();

    if ($date->between($fiscalYearStart, $fiscalYearEnd)) {
        return ['valid' => true, 'message' => 'Date matches fiscal year'];
    }

    return [
        'valid' => false,
        'message' => "Date {$date->format('d/m/Y')} is not in fiscal year $fiscalYear (should be between {$fiscalYearStart->format('d/m/Y')} and {$fiscalYearEnd->format('d/m/Y')})"
    ];
}

// Run the application
main();
