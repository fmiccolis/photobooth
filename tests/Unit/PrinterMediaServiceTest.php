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
