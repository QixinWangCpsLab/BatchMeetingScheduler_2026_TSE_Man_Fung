<?php
declare(strict_types=1);

if (!defined('BMS_APP')) {
    http_response_code(404);
    exit;
}

function excel_string(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if (is_int($value)) {
        return (string) $value;
    }
    if (is_float($value)) {
        if (floor($value) === $value && abs($value) < 1.0e15) {
            return sprintf('%.0f', $value);
        }
        return trim((string) $value);
    }
    if ($value instanceof DateTimeInterface) {
        return $value->format('Y-m-d H:i:s');
    }
    return trim((string) $value);
}

function header_key(string $header): string
{
    $header = strtolower(trim(preg_replace('/\s+/u', ' ', $header) ?? $header));
    return $header;
}

function is_import_note(array $cells): bool
{
    $blob = strtolower(implode(' ', array_map(static fn ($cell) => excel_string($cell), $cells)));
    return str_contains($blob, 'same id will be a group') || str_contains($blob, 'if empty, will be');
}

function read_xlsx_matrix(string $path): array
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
    $reader->setReadDataOnly(true);
    $sheet = $reader->load($path)->getActiveSheet();
    $rows = [];
    foreach ($sheet->getRowIterator() as $row) {
        $cells = [];
        $iterator = $row->getCellIterator();
        $iterator->setIterateOnlyExistingCells(false);
        foreach ($iterator as $cell) {
            $cells[] = $cell->getValue();
        }
        $rows[] = $cells;
    }
    return $rows;
}
