<?php

namespace Tests\Unit;

use App\Exports\Reportes\ReporteAcademicoExport;
use Maatwebsite\Excel\Excel as Writer;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ExcelZeroTest extends TestCase
{
    public function test_xlsx_keeps_zero_numeric_and_null_unknown(): void
    {
        $bytes = Excel::raw(new ReporteAcademicoExport(['columnas' => ['valor' => 'Valor'], 'filas' => [['valor' => 0], ['valor' => null]]]), Writer::XLSX);
        $file = tempnam(sys_get_temp_dir(), 'xlsx-zero-');
        try {
            file_put_contents($file, $bytes);
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertEquals(0, $sheet->getCell('A2')->getValue());
            $this->assertSame('n', $sheet->getCell('A2')->getDataType());
            $this->assertNull($sheet->getCell('A3')->getValue());
        } finally {
            unlink($file);
        }
    }
}
