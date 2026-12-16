<?php

namespace App\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reads the first sheet of an .xlsx or .csv upload into rows keyed by lower-cased header.
 * Built on PHP's zip/xml extensions, so uploads need no extra package.
 *
 * CSV: delimiter detected (comma / semicolon / tab), and Arabic text saved by Excel as Windows-1256
 * is converted to UTF-8. XLSX: long numbers such as national IDs come back without scientific notation.
 */
class SpreadsheetReader
{
    /**
     * @return array<int, array<string, string>> rows (the array key is the sheet's row number)
     */
    public function read(string $path, string $extension): array
    {
        return $this->keyByHeader($this->readRaw($path, $extension));
    }

    /** Rows as plain cell lists, without treating the first row as a header. */
    public function readRaw(string $path, string $extension): array
    {
        return strtolower($extension) === 'xlsx' ? $this->readXlsx($path) : $this->readCsv($path);
    }

    /** @param array<int, array<int, string>> $rows */
    private function keyByHeader(array $rows): array
    {
        $header = null;
        $out = [];

        foreach ($rows as $number => $cells) {
            $cells = array_map(fn ($c) => trim((string) $c), $cells);
            if (implode('', $cells) === '') {
                continue;
            }

            if ($header === null) {
                $header = array_map(fn ($h) => strtolower(preg_replace('/^\xEF\xBB\xBF/', '', $h)), $cells);
                continue;
            }

            $row = [];
            foreach ($header as $i => $name) {
                if ($name !== '') {
                    $row[$name] = $cells[$i] ?? '';
                }
            }
            $out[$number] = $row;
        }

        return $out;
    }

    /** @return array<int, array<int, string>> */
    private function readCsv(string $path): array
    {
        $content = (string) file_get_contents($path);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = @iconv('Windows-1256', 'UTF-8//IGNORE', $content);
            $content = $converted !== false ? $converted : $content;
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = ',';
        foreach ([';', "\t"] as $candidate) {
            if (substr_count($firstLine, $candidate) > substr_count($firstLine, $delimiter)) {
                $delimiter = $candidate;
            }
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];
        $number = 0;
        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $number++;
            $rows[$number] = array_map(fn ($c) => (string) $c, $cells);
        }
        fclose($stream);

        return $rows;
    }

    /** @return array<int, array<int, string>> */
    private function readXlsx(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The file could not be opened as an Excel workbook.');
        }

        try {
            $shared = $this->sharedStrings($zip);
            $sheetXml = $zip->getFromName($this->firstSheetPath($zip));
            if ($sheetXml === false) {
                throw new RuntimeException('The workbook has no readable sheet.');
            }

            $sheet = new SimpleXMLElement($sheetXml, LIBXML_NONET);
        } catch (\Exception $e) {
            throw new RuntimeException('The file could not be opened as an Excel workbook.', 0, $e);
        } finally {
            $zip->close();
        }

        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c as $cell) {
                $index = $this->columnIndex((string) $cell['r']);
                $cells[$index] = $this->cellValue($cell, $shared);
            }
            if ($cells === []) {
                continue;
            }

            $filled = [];
            for ($i = 0, $max = max(array_keys($cells)); $i <= $max; $i++) {
                $filled[$i] = $cells[$i] ?? '';
            }
            $rows[(int) $row['r']] = $filled;
        }

        return $rows;
    }

    private function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook !== false && $rels !== false) {
            $book = new SimpleXMLElement($workbook, LIBXML_NONET);
            $relations = new SimpleXMLElement($rels, LIBXML_NONET);
            $sheets = $book->sheets->sheet ?? [];
            $first = $sheets[0] ?? null;
            if ($first !== null) {
                $rid = (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($relations->Relationship as $relation) {
                    if ((string) $relation['Id'] === $rid) {
                        return 'xl/' . ltrim(preg_replace('#^/?xl/#', '', (string) $relation['Target']), '/');
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return array<int, string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $strings = [];
        foreach ((new SimpleXMLElement($xml, LIBXML_NONET))->si as $item) {
            $text = (string) $item->t;
            foreach ($item->r ?? [] as $run) {
                $text .= (string) $run->t;
            }
            $strings[] = $text;
        }

        return $strings;
    }

    /** @param array<int, string> $shared */
    private function cellValue(SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) $cell['t'];

        if ($type === 's') {
            return $shared[(int) $cell->v] ?? '';
        }
        if ($type === 'inlineStr') {
            return (string) ($cell->is->t ?? '');
        }

        $value = (string) $cell->v;

        // Excel stores long numbers such as national IDs as 1.0123456789E9.
        if (is_numeric($value) && stripos($value, 'e') !== false) {
            return number_format((float) $value, 0, '', '');
        }

        return $value;
    }

    /** "C12" → 2 */
    private function columnIndex(string $reference): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($reference));
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }
}
