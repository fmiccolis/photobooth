<?php

namespace Photobooth\Utility;

/**
 * Minimal IPP (RFC 8010) encoder/decoder, enough to ask CUPS for printer attributes.
 */
final class IppUtility
{
    public const OPERATION_GET_PRINTER_ATTRIBUTES = 0x000B;
    public const OPERATION_CUPS_GET_DEFAULT = 0x4001;

    private const TAG_OPERATION_ATTRIBUTES = 0x01;
    private const TAG_END_OF_ATTRIBUTES = 0x03;
    private const TAG_INTEGER = 0x21;
    private const TAG_BOOLEAN = 0x22;
    private const TAG_ENUM = 0x23;
    private const TAG_TEXT_WITH_LANGUAGE = 0x35;
    private const TAG_NAME_WITH_LANGUAGE = 0x36;
    private const TAG_KEYWORD = 0x44;
    private const TAG_URI = 0x45;
    private const TAG_CHARSET = 0x47;
    private const TAG_NATURAL_LANGUAGE = 0x48;

    /**
     * Builds a Get-Printer-Attributes request for $printerUri, or a
     * CUPS-Get-Default request (default destination) when it is null.
     *
     * @param string[] $requestedAttributes
     */
    public static function buildPrinterAttributesRequest(?string $printerUri, array $requestedAttributes, int $requestId = 1): string
    {
        $operation = $printerUri === null ? self::OPERATION_CUPS_GET_DEFAULT : self::OPERATION_GET_PRINTER_ATTRIBUTES;

        $message = pack('CCnN', 1, 1, $operation, $requestId);
        $message .= chr(self::TAG_OPERATION_ATTRIBUTES);
        $message .= self::encodeAttribute(self::TAG_CHARSET, 'attributes-charset', 'utf-8');
        $message .= self::encodeAttribute(self::TAG_NATURAL_LANGUAGE, 'attributes-natural-language', 'en');
        if ($printerUri !== null) {
            $message .= self::encodeAttribute(self::TAG_URI, 'printer-uri', $printerUri);
        }
        foreach (array_values($requestedAttributes) as $index => $attribute) {
            // Additional values of a multi-valued attribute carry an empty name
            $message .= self::encodeAttribute(self::TAG_KEYWORD, $index === 0 ? 'requested-attributes' : '', $attribute);
        }
        $message .= chr(self::TAG_END_OF_ATTRIBUTES);

        return $message;
    }

    /**
     * @return array{status: int, attributes: array<string, array<int, int|bool|string|null>>}
     */
    public static function parseResponse(string $body): array
    {
        if (strlen($body) < 9) {
            throw new \RuntimeException('IPP response too short');
        }

        $status = self::readUnsigned($body, 2, 2);
        $attributes = [];
        $offset = 8;
        $length = strlen($body);
        $currentName = null;

        while ($offset < $length) {
            $tag = ord($body[$offset]);
            $offset++;

            if ($tag === self::TAG_END_OF_ATTRIBUTES) {
                break;
            }
            if ($tag < 0x10) {
                // Start of a new attribute group
                $currentName = null;
                continue;
            }
            $nameLength = self::readUnsigned($body, $offset, 2);
            $offset += 2;
            $name = (string) substr($body, $offset, $nameLength);
            $offset += $nameLength;

            $valueLength = self::readUnsigned($body, $offset, 2);
            $offset += 2;
            $rawValue = (string) substr($body, $offset, $valueLength);
            $offset += $valueLength;
            if ($offset > $length) {
                throw new \RuntimeException('Truncated IPP attribute');
            }

            if ($nameLength > 0) {
                $currentName = $name;
            }
            if ($currentName === null) {
                continue;
            }

            $attributes[$currentName][] = self::decodeValue($tag, $rawValue);
        }

        return [
            'status' => $status,
            'attributes' => $attributes,
        ];
    }

    private static function encodeAttribute(int $tag, string $name, string $value): string
    {
        return chr($tag) . pack('n', strlen($name)) . $name . pack('n', strlen($value)) . $value;
    }

    private static function decodeValue(int $tag, string $value): int|bool|string|null
    {
        if ($tag >= 0x10 && $tag <= 0x1F) {
            // Out-of-band values such as "unknown" or "no-value"
            return null;
        }

        switch ($tag) {
            case self::TAG_INTEGER:
            case self::TAG_ENUM:
                if (strlen($value) !== 4) {
                    return null;
                }
                $number = self::readUnsigned($value, 0, 4);

                return $number > 0x7FFFFFFF ? $number - 0x100000000 : $number;
            case self::TAG_BOOLEAN:
                return $value !== '' && ord($value[0]) !== 0;
            case self::TAG_TEXT_WITH_LANGUAGE:
            case self::TAG_NAME_WITH_LANGUAGE:
                if (strlen($value) < 4) {
                    return null;
                }
                $languageLength = self::readUnsigned($value, 0, 2);
                if (strlen($value) < 4 + $languageLength) {
                    return null;
                }
                $textLength = self::readUnsigned($value, 2 + $languageLength, 2);

                return (string) substr($value, 4 + $languageLength, $textLength);
            default:
                return $value;
        }
    }

    private static function readUnsigned(string $data, int $offset, int $bytes): int
    {
        $value = strlen($data) >= $offset + $bytes ? unpack($bytes === 4 ? 'N' : 'n', $data, $offset) : false;
        if ($value === false) {
            throw new \RuntimeException('Truncated IPP message');
        }

        return $value[1];
    }
}
