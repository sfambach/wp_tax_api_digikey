<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\Core\Scan\ScanReader;
use Taxmod\Core\Scan\ScanReading;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyBarcode;

/**
 * The legacy 1D code of an older DigiKey bag, read by DigiKey's Barcoding API (filter `taxmod_scan_readers`, D-1789). Only
 * with the account's grant; a failed call reads nothing, so the scan goes on to the next reader.
 */
final class DigikeyBarcodeReader implements ScanReader
{
    public function read(string $raw): ?ScanReading
    {
        $connection = new Connection();

        if (! DigikeyBarcode::isLegacy($raw) || $connection->app()->values() === null || ! $connection->isConnected()) {
            return null;
        }

        try {
            return (new DigikeyClient($connection))->barcode($raw);
        } catch (DigikeyApiError) {
            return null;
        }
    }
}
