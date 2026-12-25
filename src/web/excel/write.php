<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function excel_filename(string $examCode, string $suffix): string
{
    $code = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $examCode), '-');
    if ($code === '') {
        $code = 'exam';
    }
    return $code . '-' . $suffix . '.xlsx';
}

/**
 * @param list<list<string>> $rows
 */
function write_xlsx(array $rows, string $path): void
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    foreach ($rows as $rowIndex => $row) {
        foreach (array_values($row) as $columnIndex => $value) {
            $address = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 1);
            $sheet->setCellValueExplicit($address, (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
    }
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save($path);
    $spreadsheet->disconnectWorksheets();
}

/**
 * @param array<string, list<list<string>>> $sheets
 */
function write_xlsx_book(array $sheets, string $path): void
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $first = true;
    foreach ($sheets as $title => $rows) {
        $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
        $first = false;
        $sheet->setTitle((string) $title);
        foreach ($rows as $rowIndex => $row) {
            foreach (array_values($row) as $columnIndex => $value) {
                $address = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 1);
                $sheet->setCellValueExplicit($address, (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
    }
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save($path);
    $spreadsheet->disconnectWorksheets();
}
