# Pension Contributions Analyser

A PHP command-line tool for analysing NEST pension contribution data from CSV exports, calculating shortfalls against the 8% minimum contribution requirement in UK pensions legislation

## Features

- Processes pension contribution data by fiscal year
- Validates data against fiscal year dates
- Calculates employer, member, and total contribution percentages
- Identifies contribution shortfalls
- Generates individual employee reports or overall analysis spreadsheet

## Requirements

- PHP 8.0 or higher
- Composer

## Installation

1. Clone or download this repository
2. Install dependencies:
   ```bash
   composer install
   ```

## Directory Structure

```
pen-con-error/
├── input/
│   └── 2025-26/           # Fiscal year folder (format: YYYY-YY)
│       ├── NESTContribsMth1.csv
│       ├── NESTContribsMth2.csv
│       └── ...
├── output/                # Generated reports appear here
├── analyse_pensions.php
└── composer.json
```

## CSV File Format

Input CSV files should contain rows starting with 'D' (data rows) with the following columns:

- Column A: Row type ('D')
- Column B: Member Name
- Column C: NINO
- Column D: Alternate Reference
- Column E: Pensionable Pay
- Column F: (empty)
- Column G: Employer Contribution
- Column H: Member Contribution
- Column J: Date (for validation)

File naming: `NESTContribsMth[1-12].csv` where the number represents the tax month.

## Usage

Run the script:

```bash
php analyse_pensions.php
```

You'll be prompted to:
1. Select a fiscal year to process
2. Choose output type:
   - **Individual**: Separate CSV file for each employee
   - **Overall**: Single CSV with all employees

## Output

### Individual Files
- One CSV per employee: `[NINO] - [Name].csv`
- Contains monthly breakdown with total shortfall

### Overall File
- Single file: `Overall Analysis.csv`
- All employees combined with overall shortfall total

### Columns in Output
- Month (YYYY-MM format)
- Pensionable Pay
- Employer Contribution
- Member Contribution
- Employer % (percentage of pensionable pay)
- Member % (percentage of pensionable pay)
- Total % (combined percentage)
- Shortfall % (difference from 8% minimum)
- Shortfall Amount (£)

## How It Works

1. Scans `input/` directory for fiscal year folders (format: `YYYY-YY`)
2. Reads all CSV files in the selected fiscal year folder
3. Validates dates against the fiscal year (April 6 to April 5)
4. Processes employee contribution data
5. Calculates percentages and shortfalls against 8% minimum
6. Generates output reports in `output/[fiscal-year]/`

## Tax Month Mapping

Tax months are mapped to calendar months:
- Month 1 (April) → Month 12 (March)
- Months 1-9 fall in the first year of the fiscal year
- Months 10-12 fall in the second year of the fiscal year
