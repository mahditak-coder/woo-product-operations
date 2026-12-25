<?php
declare(strict_types=1);

namespace WCPM\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCPM\Csv;

final class CsvTest extends TestCase
{
    public function testSafeCellNeutralizesSpreadsheetFormulaPrefixes(): void
    {
        $this->assertSame("'=1+1", Csv::safeCell('=1+1'));
        $this->assertSame("'+SUM(A1)", Csv::safeCell('+SUM(A1)'));
        $this->assertSame("'-1", Csv::safeCell('-1'));
        $this->assertSame("'@cmd", Csv::safeCell('@cmd'));
        $this->assertSame("'\tfoo", Csv::safeCell("\tfoo"));
        $this->assertSame("'\rfoo", Csv::safeCell("\rfoo"));
        $this->assertSame("'\xEF\xBB\xBFfoo", Csv::safeCell("\xEF\xBB\xBFfoo"));
        $this->assertSame("'=1", Csv::safeCell("'=1\x00"));
        $this->assertSame("'=2", Csv::safeCell("=2\x00"));
    }

    public function testSafeCellLeavesNormalValuesAndHandlesNonScalars(): void
    {
        $this->assertSame('regular_price', Csv::safeCell('regular_price'));
        $this->assertSame('سلام دنیا', Csv::safeCell('سلام دنیا'));
        $this->assertSame(' 100', Csv::safeCell(' 100'));
        $this->assertSame('123', Csv::safeCell(123));
        $this->assertSame('', Csv::safeCell(null));
        $this->assertSame('', Csv::safeCell([]));
        $this->assertSame('', Csv::safeCell(new \stdClass()));
        $this->assertSame('', Csv::safeCell(''));
    }

    public function testBuildProducesValidCsvWithNeutralizedCellsAndQuoting(): void
    {
        $csv = Csv::build(
            ['id', '=bad', "a,b", "say \"hi\""],
            [
                [1, '=1+1', "line1\nline2", '@mention'],
                [2, '-2', 'normal', '=cmd|/c calc'],
            ]
        );
        $parsed = [];
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, $csv);
        rewind($stream);
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $parsed[] = $row;
        }
        fclose($stream);

        $this->assertCount(3, $parsed);
        $this->assertSame(['id', "'=bad", 'a,b', 'say "hi"'], $parsed[0]);
        $this->assertSame(['1', "'=1+1", "line1\nline2", "'@mention"], $parsed[1]);
        $this->assertSame(['2', "'-2", 'normal', "'=cmd|/c calc"], $parsed[2]);
        $this->assertStringNotContainsString("\r\n", str_replace("\n", "\n", $csv));
    }

    public function testBuildHandlesEmptyRowsAndHeaders(): void
    {
        $this->assertSame("\n", Csv::build([], []));
        $csv = Csv::build(['only-header'], []);
        $this->assertSame("only-header\n", $csv);
    }
}
