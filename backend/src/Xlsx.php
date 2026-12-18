<?php
declare(strict_types=1);

namespace Familie;

/**
 * Kleiner XLSX-Schreiber ohne Zusatzpakete (nur ZipArchive). Zellen sind Texte, Zahlen oder Formeln
 * (mit vorberechnetem Wert, damit auch Vorschauen ohne Neuberechnung die Zahl zeigen).
 *
 * Zelle: null | string | int|float | ['v' => Wert, 's' => Stil, 'f' => Formel ohne „=“]
 * Stile: siehe Konstanten.
 */
final class Xlsx
{
    public const TEXT = 0;
    public const BOLD = 1;
    public const EURO = 2;
    public const EURO_BOLD = 3;
    public const HEAD = 4;
    public const PERCENT = 5;
    public const TITLE = 6;
    public const QUIET = 7;

    /** @var list<array{name:string,rows:list<list<mixed>>,widths:array<int,float>,freeze:int}> */
    private array $sheets = [];

    /**
     * @param list<list<mixed>> $rows
     * @param array<int,float> $widths Spaltenbreiten (0 = Spalte A)
     * @param int $freeze so viele Zeilen oben fixieren
     */
    public function sheet(string $name, array $rows, array $widths = [], int $freeze = 0): void
    {
        $name = mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name), 0, 31);
        $this->sheets[] = ['name' => $name, 'rows' => $rows, 'widths' => $widths, 'freeze' => $freeze];
    }

    /** Spaltenbuchstabe: 0 → A, 26 → AA */
    public static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    /** Als Datei speichern (atomar über eine Zwischendatei). */
    public function save(string $path): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('PHP-Erweiterung zip fehlt');
        }
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0770, true) && !is_dir(dirname($path))) {
            throw new \RuntimeException('Ordner nicht anlegbar: ' . dirname($path));
        }
        $tmp = $path . '.tmp';
        @unlink($tmp);
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException('Excel-Datei nicht anlegbar');
        }
        foreach ($this->parts() as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();
        rename($tmp, $path);
    }

    /** @return array<string,string> */
    public function parts(): array
    {
        $n = count($this->sheets);
        $types = '';
        $rels = '';
        $list = '';
        for ($i = 1; $i <= $n; $i++) {
            $types .= "<Override PartName=\"/xl/worksheets/sheet$i.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $rels .= "<Relationship Id=\"rId$i\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$i.xml\"/>";
            $list .= '<sheet name="' . self::esc($this->sheets[$i - 1]['name']) . "\" sheetId=\"$i\" r:id=\"rId$i\"/>";
        }
        $stylesId = $n + 1;
        $parts = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . $types . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . "<sheets>$list</sheets><calcPr calcId=\"191029\" fullCalcOnLoad=\"1\"/></workbook>",
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
                . "<Relationship Id=\"rId$stylesId\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>"
                . '</Relationships>',
            'xl/styles.xml' => self::styles(),
        ];
        foreach ($this->sheets as $i => $s) {
            $parts['xl/worksheets/sheet' . ($i + 1) . '.xml'] = $this->sheetXml($s);
        }
        return $parts;
    }

    private function sheetXml(array $s): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
        if ($s['freeze'] > 0) {
            $top = 'A' . ($s['freeze'] + 1);
            $xml .= "<sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"{$s['freeze']}\" topLeftCell=\"$top\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews>";
        }
        if ($s['widths']) {
            $xml .= '<cols>';
            foreach ($s['widths'] as $c => $w) {
                $xml .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }
        $xml .= '<sheetData>';
        foreach ($s['rows'] as $r => $row) {
            $xml .= '<row r="' . ($r + 1) . '">';
            foreach ($row as $c => $cell) {
                $xml .= self::cell(self::col($c) . ($r + 1), $cell);
            }
            $xml .= '</row>';
        }
        return $xml . '</sheetData><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
    }

    private static function cell(string $ref, mixed $cell): string
    {
        if ($cell === null || $cell === '') {
            return '';
        }
        $style = 0;
        $formula = null;
        $value = $cell;
        if (is_array($cell)) {
            $style = (int) ($cell['s'] ?? 0);
            $formula = $cell['f'] ?? null;
            $value = $cell['v'] ?? null;
        }
        $s = $style ? " s=\"$style\"" : '';
        if ($formula !== null) {
            $v = is_int($value) || is_float($value) ? '<v>' . self::num($value) . '</v>' : '';
            return "<c r=\"$ref\"$s><f>" . self::esc($formula) . "</f>$v</c>";
        }
        if (is_int($value) || is_float($value)) {
            return "<c r=\"$ref\"$s><v>" . self::num($value) . '</v></c>';
        }
        if ($value === null) {
            return $style ? "<c r=\"$ref\"$s/>" : '';
        }
        return "<c r=\"$ref\"$s t=\"inlineStr\"><is><t xml:space=\"preserve\">" . self::esc((string) $value) . '</t></is></c>';
    }

    private static function num(int|float $v): string
    {
        return is_int($v) ? (string) $v : rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
    }

    private static function esc(string $s): string
    {
        // Steuerzeichen sind in XML nicht erlaubt
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00\ &quot;€&quot;"/></numFmts>'
            . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><name val="Calibri"/></font><font><sz val="10"/><color rgb="FF666666"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDE3F0"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top style="thin"/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="8">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                   // TEXT
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                    // BOLD
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'          // EURO
            . '<xf numFmtId="164" fontId="1" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>' // EURO_BOLD
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'      // HEAD
            . '<xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'           // PERCENT 0.00%
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                    // TITLE
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                    // QUIET
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}
