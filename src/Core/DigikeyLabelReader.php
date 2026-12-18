<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

use Taxmod\Core\Scan\ScanReader;
use Taxmod\Core\Scan\ScanReading;

/**
 * The DataMatrix on a DigiKey bag (ECIA EIGP 114, ISO/IEC 15434), read the DigiKey way before the modeller's general reader:
 * there `P` is the customer's own reference («C1,C3,C5-7»), not a part, and `K` the customer's purchase order, while the
 * sales order — the number DigiKey orders carry in Taxmod — stands in `1K`. So the identifiers are the maker's part (`1P`)
 * and DigiKey's (`30P`), the order is `1K`. A label without `30P` is no DigiKey label and goes on to the next reader.
 *
 * Pure: nothing is asked of DigiKey; the 2D label carries all it needs.
 *
 * @see https://forum.digikey.com/t/digikey-product-labels-decoding-digikey-barcodes/41097
 */
final class DigikeyLabelReader implements ScanReader
{
    public const FORMAT = 'digikey';

    public function read(string $raw): ?ScanReading
    {
        $fields = self::fields($raw);

        if (($fields['30P'] ?? '') === '') {
            return null;
        }

        $identifiers = array_values(array_unique(array_filter([$fields['1P'] ?? '', $fields['30P']], static fn (string $id): bool => $id !== '')));

        return new ScanReading(self::FORMAT, identifiers: $identifiers, quantity: $fields['Q'] ?? '', order: $fields['1K'] ?? '');
    }

    /**
     * The data identifiers of a 15434 text, first value each; empty when the text is no such label. A keyboard scanner may
     * drop the group separator; the camera hands it on as «|».
     *
     * @return array<string, string>
     */
    public static function fields(string $raw): array
    {
        $text = (string) preg_replace('/^\s+|[\x04\s]+$/', '', $raw);

        if (preg_match('/^\[\)>[\x1E|]?(\d\d)[\x1D|](.*)$/s', $text, $m) !== 1) {
            return [];
        }

        $fields = [];

        foreach (preg_split('/[\x1D\x1E|]/', $m[2]) ?: [] as $field) {
            if (preg_match('/^(\d{0,3}[A-Z])(.*)$/s', trim($field), $f) === 1 && ! isset($fields[$f[1]])) {
                $fields[$f[1]] = trim($f[2]);
            }
        }

        return $fields;
    }
}
