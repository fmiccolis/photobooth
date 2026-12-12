<?php

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\IppUtility;
use PHPUnit\Framework\TestCase;

final class IppUtilityTest extends TestCase
{
    public function testGetPrinterAttributesRequestEncodesOperationAndUri(): void
    {
        $request = IppUtility::buildPrinterAttributesRequest('ipp://localhost/printers/DS40', ['marker-levels', 'marker-message'], 7);

        $header = unpack('Cmajor/Cminor/noperation/NrequestId', $request);
        if ($header === false) {
            $this->fail('Request header could not be unpacked');
        }
        $this->assertSame(1, $header['major']);
        $this->assertSame(1, $header['minor']);
        $this->assertSame(IppUtility::OPERATION_GET_PRINTER_ATTRIBUTES, $header['operation']);
        $this->assertSame(7, $header['requestId']);
        $this->assertStringContainsString($this->attribute(0x45, 'printer-uri', 'ipp://localhost/printers/DS40'), $request);
        $this->assertStringContainsString(
            $this->attribute(0x44, 'requested-attributes', 'marker-levels') . $this->attribute(0x44, '', 'marker-message'),
            $request
        );
        $this->assertSame(chr(0x03), substr($request, -1));
    }

    public function testDefaultPrinterRequestUsesCupsGetDefaultWithoutUri(): void
    {
        $request = IppUtility::buildPrinterAttributesRequest(null, ['marker-levels']);

        $this->assertSame(pack('n', IppUtility::OPERATION_CUPS_GET_DEFAULT), substr($request, 2, 2));
        $this->assertStringNotContainsString('printer-uri', $request);
    }

    public function testParseResponseDecodesPrinterAttributes(): void
    {
        $body = pack('CCnN', 1, 1, 0x0000, 7)
            . chr(0x01)
            . $this->attribute(0x47, 'attributes-charset', 'utf-8')
            . chr(0x04)
            . $this->attribute(0x42, 'marker-names', 'Ribbon')
            . $this->attribute(0x42, '', 'Paper')
            . $this->attribute(0x21, 'marker-levels', pack('N', 89))
            . $this->attribute(0x21, '', pack('N', 0xFFFFFFFE))
            . $this->attribute(0x35, 'marker-message', pack('n', 2) . 'en' . pack('n', 9) . '357 left!')
            . $this->attribute(0x13, 'printer-info', '')
            . chr(0x03);

        $response = IppUtility::parseResponse($body);

        $this->assertSame(0, $response['status']);
        $this->assertSame(['utf-8'], $response['attributes']['attributes-charset']);
        $this->assertSame(['Ribbon', 'Paper'], $response['attributes']['marker-names']);
        $this->assertSame([89, -2], $response['attributes']['marker-levels']);
        $this->assertSame(['357 left!'], $response['attributes']['marker-message']);
        $this->assertSame([null], $response['attributes']['printer-info']);
    }

    public function testParseResponseReturnsErrorStatus(): void
    {
        $body = pack('CCnN', 1, 1, 0x0406, 1) . chr(0x01) . chr(0x03);

        $this->assertSame(0x0406, IppUtility::parseResponse($body)['status']);
    }

    public function testParseResponseRejectsTruncatedAttribute(): void
    {
        $body = pack('CCnN', 1, 1, 0x0000, 1) . chr(0x04) . chr(0x21) . pack('n', 13) . 'marker-levels';

        $this->expectException(\RuntimeException::class);
        IppUtility::parseResponse($body);
    }

    private function attribute(int $tag, string $name, string $value): string
    {
        return chr($tag) . pack('n', strlen($name)) . $name . pack('n', strlen($value)) . $value;
    }
}
