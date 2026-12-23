<?php

namespace App\Support\Payroll;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

class LegacyPayrollPph21ExcelExporter
{
    private const SpreadsheetNamespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const SummaryHeaders = [
        'ID Karyawan',
        'Nama Karyawan',
        'Company',
        'Department',
        'Jumlah Periode',
        'Periode Awal',
        'Periode Akhir',
        'Total PPh 21 Dibayar',
        'Total PPh 21 Hasil Hitung',
        'Selisih',
        'Status',
    ];

    private const SummaryWidths = [14, 30, 14, 24, 15, 14, 14, 22, 24, 16, 18];

    private const DetailHeaders = [
        'ID Karyawan',
        'Nama Karyawan',
        'Periode',
        'Company',
        'Department',
        'PTKP',
        'TER',
        'Rate',
        'Total BPJS',
        'PPh 21 Dibayar',
        'PPh 21 Hasil Hitung',
        'Selisih',
        'Status',
    ];

    private const DetailWidths = [14, 30, 14, 14, 24, 10, 10, 12, 20, 20, 22, 16, 20];

    /**
     * @param  Collection<int, \App\Models\LegacyPayrollRecord>  $records
     */
    public function export(
        Collection $records,
        string $startMonth,
        string $endMonth,
    ): string {
        $summaries = $this->summaries($records);
        $periodLabel = CarbonImmutable::createFromFormat('!Y-m', $startMonth)
            ->locale('id')
            ->translatedFormat('F Y')
            .' - '
            .CarbonImmutable::createFromFormat('!Y-m', $endMonth)
                ->locale('id')
                ->translatedFormat('F Y');
        $directory = storage_path('app/private/exports');
        File::ensureDirectoryExists($directory);
        $outputPath = $directory.DIRECTORY_SEPARATOR
            ."rekap-pph21-dibayar-{$startMonth}-{$endMonth}-"
            .now()->format('Ymd-His')
            .'.xlsx';

        $this->writeArchive(
            $outputPath,
            $this->summaryWorksheet($summaries, $periodLabel),
            $this->detailWorksheet($records, $periodLabel),
        );

        return $outputPath;
    }

    /**
     * @param  Collection<int, \App\Models\LegacyPayrollRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function summaries(Collection $records): array
    {
        return $records
            ->groupBy('legacy_employee_id')
            ->map(function (Collection $employeeRecords): array {
                /** @var \App\Models\LegacyPayrollRecord $latest */
                $latest = $employeeRecords->last();
                $paidTotal = (int) $employeeRecords->sum('source_pph21');
                $calculatedTotal = (int) $employeeRecords->sum('calculated_pph21');
                $difference = $paidTotal - $calculatedTotal;
                $periods = $employeeRecords
                    ->map(fn ($record): string => (string) $record->getAttribute('batch_period_month'))
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values();

                return [
                    'legacy_employee_id' => (string) $latest->legacy_employee_id,
                    'employee_name' => $latest->employee_name,
                    'company_name' => $latest->company_name,
                    'department_name' => $latest->department_name,
                    'period_count' => $periods->count(),
                    'first_period' => $periods->first(),
                    'last_period' => $periods->last(),
                    'pph21_paid_total' => $paidTotal,
                    'calculated_pph21_total' => $calculatedTotal,
                    'difference_total' => $difference,
                    'status' => abs($difference) > 1 ? 'Ada selisih' : 'Cocok',
                ];
            })
            ->sortBy('legacy_employee_id', SORT_NATURAL)
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function summaryWorksheet(array $rows, string $periodLabel): string
    {
        $xml = $this->worksheetPrefix(self::SummaryWidths);
        $xml .= $this->titleRow('Rekap PPh 21 Dibayar Karyawan');
        $xml .= $this->subtitleRow('Rentang periode: '.$periodLabel);
        $xml .= $this->headerRow(self::SummaryHeaders);
        $rowNumber = 4;
        $totalPaid = 0;
        $totalCalculated = 0;

        foreach ($rows as $row) {
            $totalPaid += $row['pph21_paid_total'];
            $totalCalculated += $row['calculated_pph21_total'];
            $cells = $this->textCell('A'.$rowNumber, $row['legacy_employee_id'])
                .$this->textCell('B'.$rowNumber, $row['employee_name'])
                .$this->textCell('C'.$rowNumber, $row['company_name'])
                .$this->textCell('D'.$rowNumber, $row['department_name'])
                .$this->numberCell('E'.$rowNumber, $row['period_count'])
                .$this->textCell('F'.$rowNumber, $row['first_period'])
                .$this->textCell('G'.$rowNumber, $row['last_period'])
                .$this->moneyCell('H'.$rowNumber, $row['pph21_paid_total'])
                .$this->moneyCell('I'.$rowNumber, $row['calculated_pph21_total'])
                .$this->moneyCell('J'.$rowNumber, $row['difference_total'])
                .$this->textCell('K'.$rowNumber, $row['status']);
            $xml .= '<row r="'.$rowNumber.'" ht="17" customHeight="1">'.$cells.'</row>';
            $rowNumber++;
        }

        $totalCells = $this->totalTextCell('A'.$rowNumber, 'TOTAL')
            .$this->totalTextCell('B'.$rowNumber, count($rows).' karyawan')
            .$this->totalBlankCell('C'.$rowNumber)
            .$this->totalBlankCell('D'.$rowNumber)
            .$this->totalBlankCell('E'.$rowNumber)
            .$this->totalBlankCell('F'.$rowNumber)
            .$this->totalBlankCell('G'.$rowNumber)
            .$this->totalMoneyCell('H'.$rowNumber, $totalPaid)
            .$this->totalMoneyCell('I'.$rowNumber, $totalCalculated)
            .$this->totalMoneyCell('J'.$rowNumber, $totalPaid - $totalCalculated)
            .$this->totalBlankCell('K'.$rowNumber);
        $xml .= '<row r="'.$rowNumber.'" ht="18" customHeight="1">'.$totalCells.'</row>';

        return $xml.$this->worksheetSuffix(
            'A',
            'K',
            $rowNumber,
            3,
        );
    }

    /**
     * @param  Collection<int, \App\Models\LegacyPayrollRecord>  $records
     */
    private function detailWorksheet(Collection $records, string $periodLabel): string
    {
        $xml = $this->worksheetPrefix(self::DetailWidths);
        $xml .= $this->titleRow('Detail PPh 21 Dibayar per Periode');
        $xml .= $this->subtitleRow('Rentang periode: '.$periodLabel);
        $xml .= $this->headerRow(self::DetailHeaders);
        $rowNumber = 4;

        foreach ($records as $record) {
            $period = (string) $record->getAttribute('batch_period_month');
            $status = $record->validation_status === 'valid'
                ? 'Cocok'
                : ($record->validation_notes ?: 'Ada selisih');
            $cells = $this->textCell('A'.$rowNumber, $record->legacy_employee_id)
                .$this->textCell('B'.$rowNumber, $record->employee_name)
                .$this->textCell('C'.$rowNumber, $period)
                .$this->textCell('D'.$rowNumber, $record->company_name)
                .$this->textCell('E'.$rowNumber, $record->department_name)
                .$this->textCell('F'.$rowNumber, $record->ptkp)
                .$this->textCell('G'.$rowNumber, $record->ter)
                .$this->percentCell('H'.$rowNumber, (float) $record->rate_percent)
                .$this->moneyCell('I'.$rowNumber, $record->taxable_income)
                .$this->moneyCell('J'.$rowNumber, $record->source_pph21)
                .$this->moneyCell('K'.$rowNumber, $record->calculated_pph21)
                .$this->moneyCell('L'.$rowNumber, $record->pph21_difference)
                .$this->textCell('M'.$rowNumber, $status);
            $xml .= '<row r="'.$rowNumber.'" ht="17" customHeight="1">'.$cells.'</row>';
            $rowNumber++;
        }

        return $xml.$this->worksheetSuffix(
            'A',
            'M',
            max(3, $rowNumber - 1),
            3,
        );
    }

    /**
     * @param  list<int>  $widths
     */
    private function worksheetPrefix(array $widths): string
    {
        $cols = '';

        foreach ($widths as $index => $width) {
            $cols .= '<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="'.self::SpreadsheetNamespace.'">'
            .'<sheetViews><sheetView workbookViewId="0">'
            .'<pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/>'
            .'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .'<cols>'.$cols.'</cols><sheetData>';
    }

    private function worksheetSuffix(
        string $firstColumn,
        string $lastColumn,
        int $lastRow,
        int $headerRow,
    ): string {
        $filterLastRow = max($headerRow + 1, $lastRow);

        return '</sheetData>'
            .'<mergeCells count="1"><mergeCell ref="'.$firstColumn.'1:'.$lastColumn.'1"/></mergeCells>'
            .'<autoFilter ref="'.$firstColumn.$headerRow.':'.$lastColumn.$filterLastRow.'"/>'
            .'</worksheet>';
    }

    private function titleRow(string $title): string
    {
        return '<row r="1" ht="28" customHeight="1">'
            .'<c r="A1" s="1" t="inlineStr"><is><t>'.$this->escape($title).'</t></is></c>'
            .'</row>';
    }

    private function subtitleRow(string $subtitle): string
    {
        return '<row r="2" ht="18" customHeight="1">'
            .'<c r="A2" s="2" t="inlineStr"><is><t>'.$this->escape($subtitle).'</t></is></c>'
            .'</row>';
    }

    /**
     * @param  list<string>  $headers
     */
    private function headerRow(array $headers): string
    {
        $cells = '';

        foreach ($headers as $index => $header) {
            $reference = $this->columnName($index + 1).'3';
            $cells .= '<c r="'.$reference.'" s="3" t="inlineStr"><is><t>'.$this->escape($header).'</t></is></c>';
        }

        return '<row r="3" ht="26" customHeight="1">'.$cells.'</row>';
    }

    private function textCell(string $reference, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$reference.'" s="4"/>';
        }

        return '<c r="'.$reference.'" s="4" t="inlineStr"><is><t xml:space="preserve">'
            .$this->escape((string) $value)
            .'</t></is></c>';
    }

    private function numberCell(string $reference, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$reference.'" s="6"/>';
        }

        return '<c r="'.$reference.'" s="6"><v>'.(float) $value.'</v></c>';
    }

    private function moneyCell(string $reference, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$reference.'" s="5"/>';
        }

        return '<c r="'.$reference.'" s="5"><v>'.(float) $value.'</v></c>';
    }

    private function percentCell(string $reference, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$reference.'" s="7"/>';
        }

        return '<c r="'.$reference.'" s="7"><v>'.((float) $value / 100).'</v></c>';
    }

    private function totalTextCell(string $reference, string $value): string
    {
        return '<c r="'.$reference.'" s="8" t="inlineStr"><is><t>'.$this->escape($value).'</t></is></c>';
    }

    private function totalBlankCell(string $reference): string
    {
        return '<c r="'.$reference.'" s="8"/>';
    }

    private function totalMoneyCell(string $reference, mixed $value): string
    {
        return '<c r="'.$reference.'" s="9"><v>'.(float) $value.'</v></c>';
    }

    private function writeArchive(
        string $outputPath,
        string $summaryXml,
        string $detailXml,
    ): void {
        $archive = new ZipArchive;

        if ($archive->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat workbook rekap PPh 21.');
        }

        try {
            $archive->addFromString('[Content_Types].xml', $this->contentTypesXml());
            $archive->addFromString('_rels/.rels', $this->rootRelationshipsXml());
            $archive->addFromString('docProps/app.xml', $this->appPropertiesXml());
            $archive->addFromString('docProps/core.xml', $this->corePropertiesXml());
            $archive->addFromString('xl/workbook.xml', $this->workbookXml());
            $archive->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationshipsXml());
            $archive->addFromString('xl/styles.xml', $this->stylesXml());
            $archive->addFromString('xl/worksheets/sheet1.xml', $summaryXml);
            $archive->addFromString('xl/worksheets/sheet2.xml', $detailXml);
        } finally {
            $archive->close();
        }
    }

    private function contentTypesXml(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
                <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
                <Default Extension="xml" ContentType="application/xml"/>
                <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
                <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
                <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
                <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
                <Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>
                <Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>
            </Types>
            XML;
    }

    private function rootRelationshipsXml(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
                <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>
                <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>
            </Relationships>
            XML;
    }

    private function workbookXml(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
                <sheets>
                    <sheet name="Rekap PPh 21" sheetId="1" r:id="rId1"/>
                    <sheet name="Detail per Periode" sheetId="2" r:id="rId2"/>
                </sheets>
                <calcPr calcId="191029" calcMode="auto" fullCalcOnLoad="1"/>
            </workbook>
            XML;
    }

    private function workbookRelationshipsXml(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
                <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
                <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
            </Relationships>
            XML;
    }

    private function stylesXml(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
                <numFmts count="2">
                    <numFmt numFmtId="164" formatCode="#,##0"/>
                    <numFmt numFmtId="165" formatCode="0.00%"/>
                </numFmts>
                <fonts count="4">
                    <font><sz val="10"/><color rgb="FF1F2937"/><name val="Calibri"/><family val="2"/></font>
                    <font><b/><sz val="18"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>
                    <font><i/><sz val="10"/><color rgb="FF475569"/><name val="Calibri"/><family val="2"/></font>
                    <font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>
                </fonts>
                <fills count="5">
                    <fill><patternFill patternType="none"/></fill>
                    <fill><patternFill patternType="gray125"/></fill>
                    <fill><patternFill patternType="solid"><fgColor rgb="FF233B50"/><bgColor indexed="64"/></patternFill></fill>
                    <fill><patternFill patternType="solid"><fgColor rgb="FF336B87"/><bgColor indexed="64"/></patternFill></fill>
                    <fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/><bgColor indexed="64"/></patternFill></fill>
                </fills>
                <borders count="2">
                    <border><left/><right/><top/><bottom/><diagonal/></border>
                    <border><left style="thin"><color rgb="FFE2E8F0"/></left><right style="thin"><color rgb="FFE2E8F0"/></right><top style="thin"><color rgb="FFE2E8F0"/></top><bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/></border>
                </borders>
                <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
                <cellXfs count="10">
                    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
                    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
                    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
                    <xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
                    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
                    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
                    <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
                    <xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
                    <xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>
                    <xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
                </cellXfs>
                <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
            </styleSheet>
            XML;
    }

    private function appPropertiesXml(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">
                <Application>Payroll V2</Application>
            </Properties>
            XML;
    }

    private function corePropertiesXml(): string
    {
        $timestamp = now()->toAtomString();

        return <<<XML
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                <dc:creator>Payroll V2</dc:creator>
                <cp:lastModifiedBy>Payroll V2</cp:lastModifiedBy>
                <dcterms:created xsi:type="dcterms:W3CDTF">{$timestamp}</dcterms:created>
                <dcterms:modified xsi:type="dcterms:W3CDTF">{$timestamp}</dcterms:modified>
            </cp:coreProperties>
            XML;
    }

    private function columnName(int $number): string
    {
        $name = '';

        while ($number > 0) {
            $number--;
            $name = chr(65 + ($number % 26)).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }

    private function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
