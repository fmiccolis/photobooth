<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Service\PrinterMediaService;
use PHPUnit\Framework\TestCase;

final class PrinterMediaServiceTest extends TestCase
{
    private PrinterMediaService $service;

    protected function setUp(): void
    {
        $this->service = new PrinterMediaService();
        $this->service->mediaCounter = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photobooth-media-' . uniqid() . '.count';
    }

    protected function tearDown(): void
    {
        if (is_file($this->service->mediaCounter)) {
            unlink($this->service->mediaCounter);
        }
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
