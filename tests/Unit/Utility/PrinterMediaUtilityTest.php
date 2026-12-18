<?php

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\PrinterMediaUtility;
use PHPUnit\Framework\TestCase;

final class PrinterMediaUtilityTest extends TestCase
{
    public function testGutenprintMessageGivesPrintCount(): void
    {
        $result = PrinterMediaUtility::fromMarkers([
            'marker-names' => ['6x4'],
            'marker-levels' => [89],
            'marker-message' => ['"357 native prints remaining on \'6x4\' media"'],
        ]);

        $this->assertSame(['type' => 'prints', 'value' => 357, 'name' => null], $result);
    }

    public function testEmptyMediaGivesZeroPrints(): void
    {
        $result = PrinterMediaUtility::fromMarkers([
            'marker-levels' => [0],
            'marker-message' => ['0 native prints remaining on 6x4 media'],
        ]);

        $this->assertSame(['type' => 'prints', 'value' => 0, 'name' => null], $result);
    }

    public function testLowestLevelIsUsedWithoutPrintCount(): void
    {
        $result = PrinterMediaUtility::fromMarkers([
            'marker-names' => ['Black', 'Cyan', 'Magenta', 'Yellow'],
            'marker-levels' => [60, 12, -1, 45],
        ]);

        $this->assertSame(['type' => 'percent', 'value' => 12, 'name' => 'Cyan'], $result);
    }

    public function testUnknownLevelsGiveNoResult(): void
    {
        $result = PrinterMediaUtility::fromMarkers([
            'marker-names' => ['6x4'],
            'marker-levels' => [-2],
            'marker-message' => ['Unknown remaining prints on 6x4 media'],
        ]);

        $this->assertNull($result);
    }

    public function testMissingMarkersGiveNoResult(): void
    {
        $this->assertNull(PrinterMediaUtility::fromMarkers([]));
    }

    public function testPrinterIsReadFromLpDestination(): void
    {
        $this->assertSame('DS40', PrinterMediaUtility::printerFromCommand('lp -d DS40 -o landscape -o fit-to-page %s'));
        $this->assertSame('Canon_SELPHY', PrinterMediaUtility::printerFromCommand('cupsenable Canon_SELPHY; lp -dCanon_SELPHY %s'));
        $this->assertSame('My_Printer', PrinterMediaUtility::printerFromCommand("lp -o landscape -d 'My_Printer' %s"));
    }

    public function testPrinterIsReadFromLprOption(): void
    {
        $this->assertSame('DS40', PrinterMediaUtility::printerFromCommand('lpr -P DS40 %s'));
    }

    public function testDefaultPrinterWhenNoDestinationIsGiven(): void
    {
        $this->assertNull(PrinterMediaUtility::printerFromCommand('lp -o landscape -o fit-to-page %s'));
        // -P is a page list for lp, not a printer
        $this->assertNull(PrinterMediaUtility::printerFromCommand('lp -P 1 %s'));
        $this->assertNull(PrinterMediaUtility::printerFromCommand('rundll32 C:\WINDOWS\system32\shimgvw.dll,ImageView_PrintTo %s Printer_Name'));
    }

    public function testManualCounterSubtractsSentPrints(): void
    {
        $this->assertSame(
            ['type' => PrinterMediaUtility::TYPE_PRINTS, 'value' => 288, 'name' => null],
            PrinterMediaUtility::fromManualCounter(400, 112)
        );
    }

    public function testManualCounterNeverGoesBelowZero(): void
    {
        $this->assertSame(0, PrinterMediaUtility::fromManualCounter(400, 412)['value'] ?? null);
    }

    public function testManualCounterIsOffWithoutCapacity(): void
    {
        $this->assertNull(PrinterMediaUtility::fromManualCounter(0, 5));
    }

    public function testWarningStartsAtTheThreshold(): void
    {
        $prints = static fn (int $value): array => ['type' => PrinterMediaUtility::TYPE_PRINTS, 'value' => $value, 'name' => null];

        $this->assertFalse(PrinterMediaUtility::isLow($prints(21), 20));
        $this->assertTrue(PrinterMediaUtility::isLow($prints(20), 20));
        $this->assertTrue(PrinterMediaUtility::isLow($prints(0), 20));
    }

    public function testWarningIsOffWithZeroThreshold(): void
    {
        $empty = ['type' => PrinterMediaUtility::TYPE_PRINTS, 'value' => 0, 'name' => null];

        $this->assertFalse(PrinterMediaUtility::isLow($empty, 0));
    }

    public function testWarningIgnoresPercentLevels(): void
    {
        $level = ['type' => PrinterMediaUtility::TYPE_PERCENT, 'value' => 5, 'name' => 'Black'];

        $this->assertFalse(PrinterMediaUtility::isLow($level, 20));
    }

    public function testDroppingCountSettlesPendingCopies(): void
    {
        $state = ['value' => 10, 'pending' => 3, 'awaiting' => false];

        $state = PrinterMediaUtility::reconcileMediaState($state, 8);
        $this->assertSame(['value' => 8, 'pending' => 1, 'awaiting' => false], $state);
        $this->assertSame(7, PrinterMediaUtility::availablePrints(8, $state));

        // Prints from elsewhere can't make pending negative
        $state = PrinterMediaUtility::reconcileMediaState($state, 4);
        $this->assertSame(0, $state['pending']);
    }

    public function testFirstCountKeepsPendingCopies(): void
    {
        $state = ['value' => null, 'pending' => 2, 'awaiting' => false];

        $state = PrinterMediaUtility::reconcileMediaState($state, 10);
        $this->assertSame(8, PrinterMediaUtility::availablePrints(10, $state));
    }

    public function testRisingCountMeansNewMedia(): void
    {
        $state = ['value' => 0, 'pending' => 2, 'awaiting' => true];
        $this->assertNull(PrinterMediaUtility::availablePrints(0, $state));

        $state = PrinterMediaUtility::reconcileMediaState($state, 400);
        $this->assertSame(['value' => 400, 'pending' => 0, 'awaiting' => false], $state);
        $this->assertSame(400, PrinterMediaUtility::availablePrints(400, $state));
    }

    public function testMaxCopiesFollowsThePrintsLeft(): void
    {
        $this->assertSame(5, PrinterMediaUtility::maxCopies(5, null));
        $this->assertSame(5, PrinterMediaUtility::maxCopies(5, 20));
        $this->assertSame(2, PrinterMediaUtility::maxCopies(5, 2));
        $this->assertSame(0, PrinterMediaUtility::maxCopies(5, 0));
        $this->assertSame(1, PrinterMediaUtility::maxCopies(0, null));
    }

    public function testWarningAppliesToTheManualCounter(): void
    {
        $remaining = PrinterMediaUtility::fromManualCounter(400, 385);

        $this->assertNotNull($remaining);
        $this->assertTrue(PrinterMediaUtility::isLow($remaining, 20));
    }
}
