<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

use Taxmod\Core\Scan\ScanReading;

/**
 * DigiKey's Barcoding API v3 for the legacy 1D barcode on older anti-static bags: only DigiKey knows what its digits mean,
 * so the boundary asks `ProductBarcodes/{barcode}` and reads the part, the maker's part and the quantity. The 2D label needs
 * no call ({@see DigikeyLabelReader}).
 *
 * ⚠️ *DigiKey documents no length for the legacy code. A text of digits only that the modeller's EAN reader did not take is
 * tried; one call per new code, the answer (also «unknown») kept a day.*
 *
 * @see https://developer.digikey.com/products/barcode/barcoding/productbarcode
 */
final class DigikeyBarcode
{
    public const PRODUCT = '/Barcoding/v3/ProductBarcodes/';

    public static function isLegacy(string $raw): bool
    {
        return preg_match('/^\d{10,24}$/', trim($raw)) === 1;
    }

    /** @param array<string, mixed> $answer */
    public static function reading(array $answer): ?ScanReading
    {
        $digikey = trim((string) ($answer['DigiKeyPartNumber'] ?? ''));
        $maker   = trim((string) ($answer['ManufacturerPartNumber'] ?? ''));

        if ($digikey === '' && $maker === '') {
            return null;
        }

        $quantity = (int) ($answer['Quantity'] ?? 0);

        return new ScanReading(DigikeyLabelReader::FORMAT, identifiers: array_values(array_unique(array_filter([$maker, $digikey], static fn (string $id): bool => $id !== ''))),
            quantity: $quantity > 0 ? (string) $quantity : '');
    }
}
