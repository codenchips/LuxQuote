<?php

namespace Tests\Feature;

use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class FilamentSpreadsheetCompatibilityTest extends TestCase
{
    public function test_filament_can_create_styled_and_unstyled_xlsx_rows(): void
    {
        $exporter = new class(new Export, [], []) extends Exporter
        {
            public static function getColumns(): array
            {
                return [];
            }

            public static function getCompletedNotificationBody(Export $export): string
            {
                return 'Complete';
            }
        };
        $style = new Style(fontBold: true);
        $header = $exporter->makeXlsxHeaderRow(['Project', 'Quantity'], $style);
        $line = $exporter->makeXlsxRow(['Lighting', 3]);
        $this->assertTrue($header->cells[0]->style->fontBold);
        $this->assertNull($line->cells[0]->style);

        $path = tempnam(sys_get_temp_dir(), 'luxquote-xlsx-');
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow($header);
            $writer->addRow($line);
            $writer->close();

            $reader = new Reader;
            $reader->open($path);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
            $reader->close();
            $this->assertSame([['Project', 'Quantity'], ['Lighting', 3]], $rows);
        } finally {
            unlink($path);
        }
    }
}
