<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Service\PrinterMediaService;
use PHPUnit\Framework\TestCase;

final class PrinterMediaServiceTest extends TestCase
{
    private PrinterMediaService $service;

    /**
     * What the fake printer reports: an array like getRemainingWithFallback()
     * returns, null for nothing, or an exception to throw.
     *
     * @var array{type: string, value: int, name: string|null, source: string}|\Throwable|null
     */
    private array|\Throwable|null $reported = null;

    /**
     * Whether CUPS is idle, and what the printer status command writes.
     */
    private bool $idle = true;
    private string|\Throwable $statusOutput = '';
    private int $statusRuns = 0;
    private int $logged = 0;

    protected function setUp(): void
    {
        $test = $this;
        $this->service = new class ($test) extends PrinterMediaService {
            public function __construct(private PrinterMediaServiceTest $test)
            {
                parent::__construct();
            }

            protected function readRemaining(string $printCommand, int $capacity): ?array
            {
                return $this->test->reported();
            }

            protected function isPrinterIdle(string $printCommand): bool
            {
                return $this->test->idle();
            }

            protected function runStatusCommand(string $command): string
            {
                return $this->test->statusOutput();
            }

            protected function log(string $message): void
            {
                $this->test->logged();
            }
        };
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photobooth-media-' . uniqid();
        $this->service->mediaCounter = $base . '.count';
        $this->service->mediaState = $base . '.state';
    }

    protected function tearDown(): void
    {
        foreach ([$this->service->mediaCounter, $this->service->mediaState] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @internal called by the fake printer
     *
     * @return array{type: string, value: int, name: string|null, source: string}|null
     */
    public function reported(): ?array
    {
        if ($this->reported instanceof \Throwable) {
            throw $this->reported;
        }

        return $this->reported;
    }

    /**
     * @internal called by the service under test
     */
    public function logged(): void
    {
        $this->logged++;
    }

    /**
     * @internal called by the fake printer
     */
    public function idle(): bool
    {
        return $this->idle;
    }

    /**
     * @internal called by the fake printer
     */
    public function statusOutput(): string
    {
        $this->statusRuns++;
        if ($this->statusOutput instanceof \Throwable) {
            throw $this->statusOutput;
        }

        return $this->statusOutput;
    }

    private function printerHolds(int $prints): void
    {
        $this->statusOutput = 'INFO: Native Prints Remaining on Media: ' . $prints;
    }

    /**
     * Forgets when the printer was last asked and copies last booked, as if
     * enough time went by.
     */
    private function waitForNextCheck(): void
    {
        $state = json_decode((string) file_get_contents($this->service->mediaState), true);
        $this->assertIsArray($state);
        $state['checkedAt'] = 0;
        $state['bookedAt'] = 0;
        file_put_contents($this->service->mediaState, json_encode($state));
    }

    /**
     * @return array{type: string, value: int, name: string|null, source: string, available: int|null, awaiting: bool}
     */
    private function availabilityWithStatusCommand(): array
    {
        $availability = $this->service->getAvailability('lp %s', 0, 'status-command');
        $this->assertNotNull($availability);

        return $availability;
    }

    private function printerReports(int $prints, string $source = 'printer'): void
    {
        $this->reported = ['type' => 'prints', 'value' => $prints, 'name' => null, 'source' => $source];
    }

    private function available(): ?int
    {
        return $this->service->getAvailability('lp %s', 0)['available'] ?? null;
    }

    public function testCopiesAreLimitedToThePrintsLeft(): void
    {
        $this->printerReports(5);

        $this->assertNull($this->service->reservePrints('lp %s', 0, 3, true));
        $this->assertSame(2, $this->available());
        $this->assertSame(2, $this->service->reservePrints('lp %s', 0, 3, true));
        $this->assertNull($this->service->reservePrints('lp %s', 0, 2, true));
        $this->assertSame(0, $this->available());
        $this->assertSame(0, $this->service->reservePrints('lp %s', 0, 1, true));
    }

    public function testWithoutLimitCopiesAreOnlyCounted(): void
    {
        $this->printerReports(1);

        $this->assertNull($this->service->reservePrints('lp %s', 0, 3, false));
        $this->assertSame(0, $this->available());
    }

    public function testPrinterCountSettlesSentCopies(): void
    {
        $this->printerReports(5);
        $this->service->reservePrints('lp %s', 0, 3, true);

        // The driver reports the copies while they print
        $this->printerReports(3);
        $this->assertSame(2, $this->available());
        $this->printerReports(2);
        $this->assertSame(2, $this->available());
    }

    public function testFailedPrintGivesCopiesBack(): void
    {
        $this->printerReports(5);
        $this->service->reservePrints('lp %s', 0, 3, true);
        $this->service->releasePrints(3);

        $this->assertSame(5, $this->available());
    }

    public function testMediaReplacedAllowsPrintingUntilThePrinterReportsIt(): void
    {
        $this->printerReports(0);
        $this->assertSame(0, $this->service->reservePrints('lp %s', 0, 1, true));

        $this->assertTrue($this->service->markMediaReplaced());
        $availability = $this->service->getAvailability('lp %s', 0);
        $this->assertNotNull($availability);
        $this->assertTrue($availability['awaiting']);
        $this->assertArrayHasKey('available', $availability);
        $this->assertNull($availability['available']);
        $this->assertNull($this->service->reservePrints('lp %s', 0, 2, true));

        // The first job on the new media reports its count
        $this->printerReports(400);
        $availability = $this->service->getAvailability('lp %s', 0);
        $this->assertFalse($availability['awaiting'] ?? null);
        $this->assertSame(400, $availability['available'] ?? null);
    }

    public function testMediaReplacedDoesNotHideTheManualCounter(): void
    {
        $this->printerReports(0, 'manual');
        $this->assertTrue($this->service->markMediaReplaced());

        $this->printerReports(400, 'manual');
        $availability = $this->service->getAvailability('lp %s', 400);
        $this->assertNotNull($availability);
        $this->assertFalse($availability['awaiting']);
        $this->assertSame(400, $availability['available']);
    }

    public function testMediaReplacedDoesNotHideInkLevels(): void
    {
        $this->assertTrue($this->service->markMediaReplaced());

        $this->reported = ['type' => 'percent', 'value' => 80, 'name' => 'Black', 'source' => 'printer'];
        $availability = $this->service->getAvailability('lp %s', 0);
        $this->assertNotNull($availability);
        $this->assertFalse($availability['awaiting']);
        $this->assertNull($availability['available']);
    }

    public function testNewMediaUnlocksPrintingWithoutRestartingTheCounter(): void
    {
        $this->printerReports(3);
        $this->service->reservePrints('lp %s', 0, 3, true);
        $this->printerReports(0);
        $this->printerHolds(0);
        $this->assertSame(0, $this->availabilityWithStatusCommand()['available']);

        // New roll loaded: CUPS still reports 0 until a job runs
        $this->printerHolds(400);
        $this->waitForNextCheck();
        $availability = $this->availabilityWithStatusCommand();
        $this->assertSame(400, $availability['available']);
        $this->assertSame(400, $availability['value']);
        $this->assertFalse($availability['awaiting']);

        // print.php sees the new roll too, and the first job brings CUPS up to date
        $this->assertNull($this->service->reservePrints('lp %s', 0, 5, true));
        $this->assertSame(395, $this->available());
        $this->printerReports(396);
        $this->assertSame(395, $this->available());
        $this->printerReports(395);
        $this->assertSame(395, $this->available());
    }

    public function testPrinterIsAskedOnlyWhenBlocked(): void
    {
        $this->printerReports(10);
        $this->printerHolds(400);

        $this->assertSame(10, $this->availabilityWithStatusCommand()['available']);
        $this->assertSame(0, $this->statusRuns);
    }

    public function testPrinterIsAskedAtMostEveryFifteenSeconds(): void
    {
        $this->printerReports(0);
        $this->printerHolds(0);

        $this->availabilityWithStatusCommand();
        $this->availabilityWithStatusCommand();
        $this->assertSame(1, $this->statusRuns);

        $this->waitForNextCheck();
        $this->availabilityWithStatusCommand();
        $this->assertSame(2, $this->statusRuns);
    }

    public function testPrinterIsNotAskedWhilePrinting(): void
    {
        $this->printerReports(0);
        $this->printerHolds(400);
        $this->idle = false;

        $this->assertSame(0, $this->availabilityWithStatusCommand()['available']);
        $this->assertSame(0, $this->statusRuns);
    }

    public function testPrinterIsNotAskedRightAfterAPrintWasBooked(): void
    {
        // Awaiting new media, a guest prints: lp may not have queued the job yet
        $this->printerReports(0);
        $this->service->markMediaReplaced();
        $this->assertNull($this->service->reservePrints('lp %s', 0, 2, true));
        $this->printerHolds(400);

        $this->assertTrue($this->availabilityWithStatusCommand()['awaiting']);
        $this->assertSame(0, $this->statusRuns);
    }

    public function testPrinterIsNotAskedWithoutStatusCommand(): void
    {
        $this->printerReports(0);
        $this->printerHolds(400);

        $this->assertSame(0, $this->available());
        $this->assertSame(0, $this->statusRuns);
    }

    public function testFailingStatusCommandKeepsTheRestartButtonWorking(): void
    {
        $this->printerReports(0);
        $this->statusOutput = new \RuntimeException('Printer open failure');
        $this->assertSame(0, $this->availabilityWithStatusCommand()['available']);

        $this->statusOutput = 'ERROR: No matching printers found!';
        $this->waitForNextCheck();
        $this->assertSame(0, $this->availabilityWithStatusCommand()['available']);
        // Logged once, not at every check while printing stays blocked
        $this->assertSame(2, $this->statusRuns);
        $this->assertSame(1, $this->logged);

        $this->service->markMediaReplaced();
        $this->assertTrue($this->availabilityWithStatusCommand()['awaiting']);
        $this->assertNull($this->service->reservePrints('lp %s', 0, 3, true));
    }

    public function testRestartCounterAsksThePrinterAtOnce(): void
    {
        $this->printerReports(0);
        $this->printerHolds(0);
        $this->availabilityWithStatusCommand();

        $this->service->markMediaReplaced();
        $this->printerHolds(400);
        $availability = $this->availabilityWithStatusCommand();
        $this->assertFalse($availability['awaiting']);
        $this->assertSame(400, $availability['available']);
    }

    public function testManualCounterIsNotCountedTwice(): void
    {
        $this->printerReports(10, 'manual');

        $this->assertNull($this->service->reservePrints('lp %s', 0, 3, true));
        $this->assertSame(10, $this->available());
        $this->assertSame(10, $this->service->reservePrints('lp %s', 0, 11, true));
    }

    public function testPrintingGoesOnWhenCupsDoesNotAnswer(): void
    {
        $this->reported = new \RuntimeException('Cannot connect to CUPS');

        $this->assertNull($this->service->reservePrints('lp %s', 0, 5, true));
    }

    public function testManualCountStartsAtZero(): void
    {
        $this->assertSame(0, $this->service->getManualCount());
    }

    public function testManualPrintsAddUpAndReset(): void
    {
        $this->assertTrue($this->service->addManualPrints(1));
        $this->assertTrue($this->service->addManualPrints(3));
        $this->assertSame(4, $this->service->getManualCount());

        $this->assertTrue($this->service->resetManualCount());
        $this->assertSame(0, $this->service->getManualCount());
        $this->assertTrue($this->service->resetManualCount());
    }
}
