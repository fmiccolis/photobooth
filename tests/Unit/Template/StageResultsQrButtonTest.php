<?php

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Configuration\PhotoboothConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class StageResultsQrButtonTest extends TestCase
{
    public function testQrButtonIsShownWhenEnabledAndInlineResultQrIsHidden(): void
    {
        $html = $this->render(['enabled' => true, 'result' => 'hidden']);

        self::assertStringContainsString('data-command="qrbtn"', $html);
    }

    public function testQrButtonIsHiddenWhenInlineResultQrIsPositioned(): void
    {
        $html = $this->render(['enabled' => true, 'result' => 'right right--top']);

        self::assertStringNotContainsString('data-command="qrbtn"', $html);
    }

    public function testQrButtonIsHiddenWhenQrIsDisabled(): void
    {
        $html = $this->render(['enabled' => false, 'result' => 'hidden']);

        self::assertStringNotContainsString('data-command="qrbtn"', $html);
    }

    private function render(array $qr): string
    {
        $config = (new Processor())->processConfiguration(
            new PhotoboothConfiguration(),
            [['qr' => $qr, 'ui' => ['result_buttons' => true]]]
        );
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/template/components/stage.results.php';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
