<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Bộ ghi file .xlsx tối giản — đủ để xuất một bảng phẳng, mở được bằng Microsoft Excel.
 *
 * Vì sao tự viết: dự án KHÔNG có `maatwebsite/excel` (xem `composer.json`), mà thêm
 * một thư viện chỉ để xuất một bảng khách hàng thì phải `composer require` trên máy
 * production đang chạy. `ZipArchive` đã bật sẵn ở PHP của server này, và định dạng
 * xlsx chỉ là một file zip chứa vài XML.
 *
 * Ba quyết định cố ý:
 *
 * - **Ghi dần ra file tạm, không dựng chuỗi trong RAM**: danh sách khách có thể lớn
 *   dần theo năm. Ghi từng dòng nên bộ nhớ phẳng, bao nhiêu dòng cũng vậy.
 * - **Ô chữ dùng `inlineStr`, KHÔNG dùng bảng sharedStrings**: bỏ được một file XML
 *   và một lượt gom chuỗi trong RAM. Excel đọc `inlineStr` bình thường.
 * - **Mọi thứ trừ số đều là CHỮ**: số điện thoại `0912…` mà để Excel đoán kiểu là
 *   nó nuốt số 0 đầu, mã khách `007` cũng vậy.
 */
class SimpleXlsxWriter
{
    /** @var resource|null */
    private $handle = null;

    private string $sheetPath;

    private int $rowIndex = 0;

    private int $columnCount = 0;

    public function __construct(private string $sheetName = 'Sheet1')
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsxsheet');

        if ($path === false) {
            throw new RuntimeException('Không tạo được file tạm cho sheet.');
        }

        $this->sheetPath = $path;
        $handle = fopen($this->sheetPath, 'w');

        if ($handle === false) {
            throw new RuntimeException('Không mở được file tạm cho sheet.');
        }

        $this->handle = $handle;

        fwrite($this->handle, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>');
        fwrite($this->handle, '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">');
    }

    /**
     * Dòng tiêu đề — in đậm (style 1) và ghim lại khi cuộn.
     *
     * @param  array<int, string>  $headers
     */
    public function writeHeader(array $headers): void
    {
        $this->columnCount = count($headers);

        // `sheetView` + `cols` phải nằm TRƯỚC `sheetData` theo lược đồ, nên chỉ ghi
        // được ở đây — lúc đã biết số cột.
        fwrite($this->handle, '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        fwrite($this->handle, $this->columnsXml($headers));
        fwrite($this->handle, '<sheetData>');

        $this->writeRow($headers, true);
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public function writeRow(array $values, bool $isHeader = false): void
    {
        $this->rowIndex++;
        $style = $isHeader ? ' s="1"' : '';

        fwrite($this->handle, '<row r="'.$this->rowIndex.'">');

        $column = 0;
        foreach ($values as $value) {
            $column++;
            $ref = $this->columnLetter($column).$this->rowIndex;

            if (! $isHeader && is_int($value)) {
                fwrite($this->handle, '<c r="'.$ref.'"'.$style.'><v>'.$value.'</v></c>');

                continue;
            }

            $text = $this->sanitize((string) ($value ?? ''));

            if ($text === '') {
                fwrite($this->handle, '<c r="'.$ref.'"'.$style.' t="inlineStr"/>');

                continue;
            }

            fwrite($this->handle, '<c r="'.$ref.'"'.$style.' t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>');
        }

        fwrite($this->handle, '</row>');
    }

    /**
     * Đóng sheet, đóng gói thành .xlsx và trả về đường dẫn file tạm.
     *
     * Người gọi chịu trách nhiệm xoá file (dùng `deleteFileAfterSend`).
     */
    public function finish(): string
    {
        fwrite($this->handle, '</sheetData></worksheet>');
        fclose($this->handle);
        $this->handle = null;

        $xlsxPath = tempnam(sys_get_temp_dir(), 'xlsx');

        if ($xlsxPath === false) {
            @unlink($this->sheetPath);

            throw new RuntimeException('Không tạo được file tạm cho xlsx.');
        }

        $zip = new ZipArchive;

        if ($zip->open($xlsxPath, ZipArchive::OVERWRITE) !== true) {
            @unlink($this->sheetPath);
            @unlink($xlsxPath);

            throw new RuntimeException('Không mở được file zip để ghi xlsx.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->addFile($this->sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();

        @unlink($this->sheetPath);

        return $xlsxPath;
    }

    /**
     * Bề rộng cột ước theo độ dài tiêu đề — không đo được nội dung vì lúc này chưa
     * đọc dòng nào, nhưng vẫn hơn hẳn để mặc định 8 ký tự (cột nào cũng `####`).
     *
     * @param  array<int, string>  $headers
     */
    private function columnsXml(array $headers): string
    {
        $xml = '<cols>';

        foreach (array_values($headers) as $index => $header) {
            $width = max(12, min(46, mb_strlen((string) $header) + 6));
            $xml .= '<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>';
        }

        return $xml.'</cols>';
    }

    private function columnLetter(int $index): string
    {
        $letter = '';

        while ($index > 0) {
            $index--;
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26);
        }

        return $letter;
    }

    /**
     * Escape XML + vứt ký tự điều khiển.
     *
     * Bắt buộc: XML 1.0 KHÔNG chở được byte 0x00–0x08/0x0B/0x0C/0x0E–0x1F, dữ liệu
     * cũ dính một ký tự như vậy là Excel báo "file bị hỏng" cho cả bảng.
     */
    private function sanitize(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);

        if ($clean === null) {
            // Chuỗi không hợp lệ UTF-8 làm `preg_replace` trả null — lọc lại theo byte.
            $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
        }

        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(): string
    {
        // Tên sheet Excel cấm 7 ký tự và chặn quá 31 ký tự.
        $name = str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $this->sheetName);
        $name = mb_substr(trim($name) ?: 'Sheet1', 0, 31);

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.htmlspecialchars($name, ENT_QUOTES | ENT_XML1, 'UTF-8').'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    /** Hai style: 0 = thường, 1 = đậm (dùng cho dòng tiêu đề). */
    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'</styleSheet>';
    }
}
