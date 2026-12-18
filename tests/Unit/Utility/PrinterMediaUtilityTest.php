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

    /**
     * @return array{value: int|null, pending: int, awaiting: bool, direct: int|null, directBase: int|null, checkedAt: int, bookedAt: int, directFailing: bool}
     */
    private function state(?int $value, int $pending, bool $awaiting = false): array
    {
        return ['value' => $value, 'pending' => $pending, 'awaiting' => $awaiting] + PrinterMediaUtility::emptyMediaState();
    }

    public function testStatusOutputOfTheDnpBackend(): void
    {
        $output = "INFO: Printer Status: Idle (0)\n"
            . "INFO: Native Prints Available on New Media: 400\n"
            . "INFO: Native Prints Remaining on Media: 357\n"
            . "INFO: Half-Size Prints Remaining on Media: 714\n";

        $this->assertSame(357, PrinterMediaUtility::fromStatusOutput($output));
    }

    public function testStatusOutputOfOtherCommands(): void
    {
        $this->assertSame(357, PrinterMediaUtility::fromStatusOutput('357 native prints remaining on 6x4 media'));
        $this->assertSame(42, PrinterMediaUtility::fromStatusOutput("42\n"));
        $this->assertSame(0, PrinterMediaUtility::fromStatusOutput('INFO: Native Prints Remaining on Media: 0'));
    }

    public function testStatusOutputWithoutCount(): void
    {
        $this->assertNull(PrinterMediaUtility::fromStatusOutput('ERROR: Printer open failure (No matching printers found!)'));
        $this->assertNull(PrinterMediaUtility::fromStatusOutput('INFO: Native Prints Available on New Media: 400'));
        $this->assertNull(PrinterMediaUtility::fromStatusOutput('INFO: Native Prints Remaining on Media: -1'));
        $this->assertNull(PrinterMediaUtility::fromStatusOutput(''));
    }

    public function testDirectCountWinsUntilCupsReportsSomethingNew(): void
    {
        // CUPS still reports the empty roll, the printer has a new one
        $state = PrinterMediaUtility::applyCupsCount($this->state(null, 0), 0);
        $state = PrinterMediaUtility::applyDirectCount($state, 400, 0);
        $this->assertSame(400, PrinterMediaUtility::availablePrints(400, $state));

        // Copies sent on the new roll, CUPS not updated yet
        $state['pending'] = 5;
        $state = PrinterMediaUtility::applyCupsCount($state, 0);
        $this->assertSame(400, $state['value']);
        $this->assertSame(395, PrinterMediaUtility::availablePrints(400, $state));

        // The job updates CUPS: the direct count gives way and the drop settles the copies
        $state = PrinterMediaUtility::applyCupsCount($state, 397);
        $this->assertNull($state['direct']);
        $this->assertSame(2, $state['pending']);
        $this->assertSame(395, PrinterMediaUtility::availablePrints(397, $state));
    }

    public function testDirectCountEndsAnAwaitedMediaChange(): void
    {
        $state = PrinterMediaUtility::applyDirectCount($this->state(0, 3, true), 400, 0);

        $this->assertFalse($state['awaiting']);
        $this->assertSame(0, $state['pending']);
        $this->assertSame(400, PrinterMediaUtility::availablePrints(400, $state));
    }

    public function testDroppingCountSettlesPendingCopies(): void
    {
        $state = $this->state(10, 3);

        $state = PrinterMediaUtility::reconcileMediaState($state, 8);
        $this->assertSame([8, 1, false], [$state['value'], $state['pending'], $state['awaiting']]);
        $this->assertSame(7, PrinterMediaUtility::availablePrints(8, $state));

        // Prints from elsewhere can't make pending negative
        $state = PrinterMediaUtility::reconcileMediaState($state, 4);
        $this->assertSame(0, $state['pending']);
    }

    public function testFirstCountKeepsPendingCopies(): void
    {
        $state = $this->state(null, 2);

        $state = PrinterMediaUtility::reconcileMediaState($state, 10);
        $this->assertSame(8, PrinterMediaUtility::availablePrints(10, $state));
    }

    public function testRisingCountMeansNewMedia(): void
    {
        $state = $this->state(0, 2, true);
        $this->assertNull(PrinterMediaUtility::availablePrints(0, $state));

        $state = PrinterMediaUtility::reconcileMediaState($state, 400);
        $this->assertSame([400, 0, false], [$state['value'], $state['pending'], $state['awaiting']]);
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
