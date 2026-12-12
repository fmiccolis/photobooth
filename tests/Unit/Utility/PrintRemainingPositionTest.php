<?php

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\PrintRemainingPosition;
use PHPUnit\Framework\TestCase;

final class PrintRemainingPositionTest extends TestCase
{
    public function testFreeCornerIsKept(): void
    {
        $this->assertSame('bottom-left', PrintRemainingPosition::resolve($this->config('bottom-left')));
    }

    public function testInvalidPositionFallsBackToDefault(): void
    {
        $this->assertSame('bottom-left', PrintRemainingPosition::resolve($this->config('middle')));
    }

    public function testLogoCornerMovesBadgeAlongSameEdge(): void
    {
        $config = $this->config('bottom-left', ['logo' => ['enabled' => true, 'position' => 'bottom_left']]);

        $this->assertSame(['bottom-left'], PrintRemainingPosition::occupiedCorners($config));
        $this->assertSame('bottom-right', PrintRemainingPosition::resolve($config));
    }

    public function testDisabledLogoDoesNotOccupyCorner(): void
    {
        $config = $this->config('top-left', ['logo' => ['enabled' => false, 'position' => 'top_left']]);

        $this->assertSame('top-left', PrintRemainingPosition::resolve($config));
    }

    public function testForkBadgeOccupiesTopRight(): void
    {
        $config = $this->config('top-right', ['ui' => ['show_fork' => true]]);

        $this->assertSame('top-left', PrintRemainingPosition::resolve($config));
    }

    public function testStartScreenQrOccupiesItsCorner(): void
    {
        $config = $this->config('bottom-right', [
            'start_screen' => ['qr_visible' => true, 'qr_url' => 'https://example.com/gallery', 'qr_position' => 'bottom_right'],
        ]);

        $this->assertSame(['bottom-right'], PrintRemainingPosition::occupiedCorners($config));
        $this->assertSame('bottom-left', PrintRemainingPosition::resolve($config));
    }

    public function testStartScreenQrWithoutUrlIsNotShown(): void
    {
        $config = $this->config('bottom-right', [
            'start_screen' => ['qr_visible' => true, 'qr_url' => ' ', 'qr_position' => 'bottom_right'],
        ]);

        $this->assertSame('bottom-right', PrintRemainingPosition::resolve($config));
    }

    public function testVisibleStartTextOccupiesItsCorner(): void
    {
        $config = $this->config('top-left', [
            'ui' => ['startpage_text_position' => 'left-top'],
            'start_screen' => ['title_visible' => true],
        ]);

        $this->assertSame(['top-left'], PrintRemainingPosition::occupiedCorners($config));
    }

    public function testHiddenStartTextDoesNotOccupyCorner(): void
    {
        $config = $this->config('top-left', ['ui' => ['startpage_text_position' => 'left-top']]);

        $this->assertSame([], PrintRemainingPosition::occupiedCorners($config));
    }

    public function testCenteredLogoForcesStartTextToBottomCenter(): void
    {
        $config = $this->config('top-left', [
            'logo' => ['enabled' => true, 'position' => 'center'],
            'ui' => ['startpage_text_position' => 'left-top'],
            'event' => ['enabled' => true],
        ]);

        $this->assertSame([], PrintRemainingPosition::occupiedCorners($config));
    }

    public function testFallsBackToOtherEdgeWhenSameEdgeIsTaken(): void
    {
        $config = $this->config('top-left', [
            'logo' => ['enabled' => true, 'position' => 'top_left'],
            'ui' => ['show_fork' => true],
        ]);

        $this->assertSame('bottom-left', PrintRemainingPosition::resolve($config));
    }

    public function testThreeTakenCornersLeaveTheFourth(): void
    {
        $config = $this->config('bottom-right', [
            'logo' => ['enabled' => true, 'position' => 'top_left'],
            'ui' => ['show_fork' => true, 'startpage_text_position' => 'right-bottom'],
            'event' => ['enabled' => true],
        ]);

        $this->assertSame('bottom-left', PrintRemainingPosition::resolve($config));
    }

    private function config(string $position, array $overrides = []): array
    {
        return array_replace_recursive([
            'print' => ['remaining_position' => $position],
            'logo' => ['enabled' => false, 'position' => 'center'],
            'ui' => ['show_fork' => false, 'startpage_text_position' => 'bottom'],
            'event' => ['enabled' => false],
            'start_screen' => ['title_visible' => false, 'subtitle_visible' => false],
        ], $overrides);
    }
}
