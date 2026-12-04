<?php

namespace App\Support\Xlsx;

use App\Support\Xlsx\Exceptions\XlsxWorkbookException;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use ZipArchive;

class SimpleXlsxWorkbook
{
    /**
     * @param  array<int, array{name: string, rows: array<int, array<int, bool|float|int|string|null>>}>  $sheets
     */
    public function write(array $sheets, string $path): void
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new XlsxWorkbookException('Không thể tạo thư mục tạm cho file Excel.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new XlsxWorkbookException('Không thể tạo file Excel.');
        }

        $sheetNames = array_map(fn (array $sheet) => $sheet['name'], $sheets);

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml(count($sheets)));
        $zip->addFromString('_rels/.rels', $this->buildRootRelationshipsXml());
        $zip->addFromString('docProps/app.xml', $this->buildAppPropertiesXml($sheetNames));
        $zip->addFromString('docProps/core.xml', $this->buildCorePropertiesXml());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($sheetNames));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelationshipsXml(count($sheets)));

        foreach (array_values($sheets) as $index => $sheet) {
            $zip->addFromString(
                'xl/worksheets/sheet'.($index + 1).'.xml',
                $this->buildWorksheetXml($sheet['rows'])
            );
        }

        $zip->close();
    }

    /**
     * @return array<string, array<int, array<int, bool|string|null>>>
     */
    public function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new XlsxWorkbookException('Không thể mở file Excel.');
        }

        $sheetMappings = $this->readSheetMappings($zip);
        $sharedStrings = $this->readSharedStrings($zip);
        $sheets = [];

        foreach ($sheetMappings as $sheetName => $worksheetPath) {
            $xml = $zip->getFromName($worksheetPath);
            if (! is_string($xml)) {
                continue;
            }

            $sheets[$sheetName] = $this->readWorksheetRows($xml, $sharedStrings);
        }

        $zip->close();

        return $sheets;
    }

    private function buildContentTypesXml(int $sheetCount): string
    {
        $overrides = '';

        for ($sheetIndex = 1; $sheetIndex <= $sheetCount; $sheetIndex++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$sheetIndex.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            .$overrides
            .'</Types>';
    }

    private function buildRootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  array<int, string>  $sheetNames
     */
    private function buildAppPropertiesXml(array $sheetNames): string
    {
        $titles = '';

        foreach ($sheetNames as $sheetName) {
            $titles .= '<vt:lpstr>'.$this->escapeXml($sheetName).'</vt:lpstr>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            .'<Application>WeddingPrint</Application>'
            .'<HeadingPairs><vt:vector size="2" baseType="variant"><vt:variant><vt:lpstr>Worksheets</vt:lpstr></vt:variant><vt:variant><vt:i4>'.count($sheetNames).'</vt:i4></vt:variant></vt:vector></HeadingPairs>'
            .'<TitlesOfParts><vt:vector size="'.count($sheetNames).'" baseType="lpstr">'.$titles.'</vt:vector></TitlesOfParts>'
            .'</Properties>';
    }

    private function buildCorePropertiesXml(): string
    {
        $timestamp = (new DateTimeImmutable)->format('Y-m-d\TH:i:s\Z');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:creator>Codex</dc:creator>'
            .'<cp:lastModifiedBy>Codex</cp:lastModifiedBy>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.$timestamp.'</dcterms:created>'
            .'<dcterms:modified xsi:type="dcterms:W3CDTF">'.$timestamp.'</dcterms:modified>'
            .'</cp:coreProperties>';
    }

    /**
     * @param  array<int, string>  $sheetNames
     */
    private function buildWorkbookXml(array $sheetNames): string
    {
        $sheets = '';

        foreach (array_values($sheetNames) as $index => $sheetName) {
            $sheetId = $index + 1;
            $sheets .= '<sheet name="'.$this->escapeXml($sheetName).'" sheetId="'.$sheetId.'" r:id="rId'.$sheetId.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheets.'</sheets>'
            .'</workbook>';
    }

    private function buildWorkbookRelationshipsXml(int $sheetCount): string
    {
        $relationships = '';

        for ($sheetIndex = 1; $sheetIndex <= $sheetCount; $sheetIndex++) {
            $relationships .= '<Relationship Id="rId'.$sheetIndex.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$sheetIndex.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$relationships
            .'</Relationships>';
    }

    /**
     * @param  array<int, array<int, bool|float|int|string|null>>  $rows
     */
    private function buildWorksheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach (array_values($rows) as $rowIndex => $row) {
            $xml .= '<row r="'.($rowIndex + 1).'">';

            foreach (array_values($row) as $columnIndex => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $cellReference = $this->columnIndexToLetters($columnIndex + 1).($rowIndex + 1);

                if (is_bool($value)) {
                    $xml .= '<c r="'.$cellReference.'" t="b"><v>'.($value ? '1' : '0').'</v></c>';

                    continue;
                }

                if (is_int($value) || is_float($value)) {
                    $xml .= '<c r="'.$cellReference.'"><v>'.$this->escapeXml($this->normalizeNumber($value)).'</v></c>';

                    continue;
                }

                $xml .= '<c r="'.$cellReference.'" t="inlineStr"><is><t xml:space="preserve">'.$this->escapeXml((string) $value).'</t></is></c>';
            }

            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }

    /**
     * @return array<string, string>
     */
    private function readSheetMappings(ZipArchive $zip): array
    {
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $relationsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if (! is_string($workbookXml) || ! is_string($relationsXml)) {
            throw new XlsxWorkbookException('File Excel không hợp lệ: thiếu workbook.');
        }

        $relationTargets = [];
        $relationDocument = $this->loadXmlDocument($relationsXml);
        $relationXPath = new DOMXPath($relationDocument);
        $relationXPath->registerNamespace('rel', 'http://schemas.openxmlformats.org/package/2006/relationships');

        foreach ($relationXPath->query('/rel:Relationships/rel:Relationship') as $relationNode) {
            if (! $relationNode instanceof DOMElement) {
                continue;
            }

            $relationTargets[$relationNode->getAttribute('Id')] = 'xl/'.$relationNode->getAttribute('Target');
        }

        $document = $this->loadXmlDocument($workbookXml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        $sheets = [];

        foreach ($xpath->query('/main:workbook/main:sheets/main:sheet') as $sheetNode) {
            if (! $sheetNode instanceof DOMElement) {
                continue;
            }

            $relationId = $sheetNode->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if ($relationId === '' || ! isset($relationTargets[$relationId])) {
                continue;
            }

            $sheets[$sheetNode->getAttribute('name')] = $relationTargets[$relationId];
        }

        return $sheets;
    }

    /**
     * @return array<int, string>
     */
    private function readSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if (! is_string($xml)) {
            return [];
        }

        $document = $this->loadXmlDocument($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $sharedStrings = [];

        foreach ($xpath->query('/main:sst/main:si') as $stringNode) {
            if (! $stringNode instanceof DOMElement) {
                continue;
            }

            $sharedStrings[] = $this->readInlineStringValue($stringNode->childNodes);
        }

        return $sharedStrings;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return array<int, array<int, bool|string|null>>
     */
    private function readWorksheetRows(string $xml, array $sharedStrings): array
    {
        $document = $this->loadXmlDocument($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $rows = [];

        foreach ($xpath->query('/main:worksheet/main:sheetData/main:row') as $rowNode) {
            if (! $rowNode instanceof DOMElement) {
                continue;
            }

            $row = [];

            foreach ($xpath->query('main:c', $rowNode) as $cellNode) {
                if (! $cellNode instanceof DOMElement) {
                    continue;
                }

                $reference = $cellNode->getAttribute('r');
                $columnLetters = preg_replace('/\d+/', '', $reference) ?? '';
                $columnIndex = $columnLetters !== '' ? $this->columnLettersToIndex($columnLetters) : (count($row) + 1);
                $row[$columnIndex - 1] = $this->readCellValue($xpath, $cellNode, $sharedStrings);
            }

            if ($row === []) {
                $rows[] = [];

                continue;
            }

            ksort($row);
            $maxIndex = max(array_keys($row));
            $normalized = [];

            for ($index = 0; $index <= $maxIndex; $index++) {
                $normalized[$index] = $row[$index] ?? null;
            }

            $rows[] = $normalized;
        }

        return $rows;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    private function readCellValue(DOMXPath $xpath, DOMElement $cellNode, array $sharedStrings): bool|string|null
    {
        $type = $cellNode->getAttribute('t');
        $valueNode = $xpath->query('main:v', $cellNode)->item(0);

        if ($type === 'inlineStr') {
            $inlineString = $xpath->query('main:is', $cellNode)->item(0);

            return $inlineString instanceof DOMElement
                ? $this->readInlineStringValue($inlineString->childNodes)
                : '';
        }

        if ($type === 's') {
            $sharedIndex = $valueNode?->textContent;

            return ($sharedIndex !== null && isset($sharedStrings[(int) $sharedIndex]))
                ? $sharedStrings[(int) $sharedIndex]
                : null;
        }

        if ($type === 'b') {
            return $valueNode?->textContent === '1';
        }

        if ($type === 'str') {
            return $valueNode?->textContent;
        }

        return $valueNode?->textContent;
    }

    private function readInlineStringValue(DOMNodeList $nodes): string
    {
        $value = '';

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            if ($node->localName === 't') {
                $value .= $node->textContent;

                continue;
            }

            if ($node->localName === 'r') {
                foreach ($node->childNodes as $childNode) {
                    if ($childNode instanceof DOMElement && $childNode->localName === 't') {
                        $value .= $childNode->textContent;
                    }
                }
            }
        }

        return $value;
    }

    private function loadXmlDocument(string $xml): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);

        $document = new DOMDocument;
        $loaded = $document->loadXML($xml);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new XlsxWorkbookException('File Excel không hợp lệ: không đọc được XML.');
        }

        return $document;
    }

    private function columnIndexToLetters(int $columnIndex): string
    {
        $letters = '';

        while ($columnIndex > 0) {
            $modulo = ($columnIndex - 1) % 26;
            $letters = chr(65 + $modulo).$letters;
            $columnIndex = intdiv($columnIndex - $modulo - 1, 26);
        }

        return $letters;
    }

    private function columnLettersToIndex(string $letters): int
    {
        $index = 0;

        foreach (str_split(strtoupper($letters)) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index;
    }

    private function normalizeNumber(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $formatted = sprintf('%.15F', $value);

        return rtrim(rtrim($formatted, '0'), '.');
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
