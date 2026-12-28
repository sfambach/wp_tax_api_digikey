<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

/**
 * DigiKey's Product Information API v4: the keyword search and its answer read into offers for the purchasing page of
 * Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6). A DigiKey number, a maker number or words all go to the
 * keyword search; DigiKey puts exact matches first.
 *
 * Every package of a product (cut tape, reel, bulk) is an offer of its own with its own DigiKey number and price breaks.
 *
 * ```mermaid
 * flowchart LR
 *   T["POST oauth2/token (client credentials)"] --> Q["POST products/v4/search/keyword"] --> P["Products · ProductVariations"] --> O["Angebote: Nr., Preis für Menge, Lager"]
 * ```
 *
 * @see https://developer.digikey.com/products/product-information-v4/productsearch
 */
final class DigikeySearch
{
    public const MERCHANT = 'DigiKey';
    public const BASE     = 'https://api.digikey.com';
    public const TOKEN    = '/v1/oauth2/token';
    public const KEYWORD  = '/products/v4/search/keyword';

    /** Products asked per search; each may bring several packages. */
    private const RECORDS = 10;

    /** @return array<string, mixed> the JSON body of a keyword search */
    public static function request(string $query): array
    {
        $query = trim($query);

        if ($query === '') {
            throw DigikeyApiError::emptyQuery();
        }

        return ['Keywords' => $query, 'Limit' => self::RECORDS, 'Offset' => 0];
    }

    /**
     * The headers of a search: DigiKey prices in the site's currency, Germany in euro.
     *
     * @return array<string, string>
     */
    public static function headers(string $clientId, string $token, string $site = 'DE', string $currency = 'EUR'): array
    {
        return [
            'Content-Type'               => 'application/json',
            'Accept'                     => 'application/json',
            'Authorization'              => 'Bearer ' . $token,
            'X-DIGIKEY-Client-Id'        => $clientId,
            'X-DIGIKEY-Locale-Site'      => $site,
            'X-DIGIKEY-Locale-Language'  => 'de',
            'X-DIGIKEY-Locale-Currency'  => $currency,
        ];
    }

    /**
     * The access token from the token answer, with its lifetime in seconds.
     *
     * @param array<string, mixed> $answer
     * @return array{0: string, 1: int}
     */
    public static function token(array $answer): array
    {
        $token = trim((string) ($answer['access_token'] ?? ''));

        if ($token === '') {
            throw DigikeyApiError::refused(self::errorText($answer) ?? 'no access token');
        }

        return [$token, max(60, (int) ($answer['expires_in'] ?? 600))];
    }

    /**
     * @param array<string, mixed> $answer the decoded JSON
     * @return list<array{merchant: string, number: string, maker: string, maker_number: string, description: string, stock: int, breaks: list<array{0: int, 1: float|int|string}>, currency: string, min: int, mult: int, url: string}>
     */
    public static function offers(array $answer, string $currency = 'EUR'): array
    {
        if (! isset($answer['Products']) && ! isset($answer['ExactMatches']) && ($error = self::errorText($answer)) !== null) {
            throw DigikeyApiError::refused($error);
        }

        $currency = (string) ($answer['SearchLocaleUsed']['Currency'] ?? $currency);
        $out      = [];
        $seen     = [];

        foreach ([...(array) ($answer['ExactMatches'] ?? []), ...(array) ($answer['Products'] ?? [])] as $product) {
            if (! is_array($product)) {
                continue;
            }

            $variations = array_values(array_filter((array) ($product['ProductVariations'] ?? []), 'is_array'));

            foreach ($variations as $variation) {
                $number = trim((string) ($variation['DigiKeyProductNumber'] ?? ''));

                if ($number === '' || isset($seen[$number])) {
                    continue;
                }

                $seen[$number] = true;
                $breaks        = [];

                foreach ((array) ($variation['StandardPricing'] ?? []) as $break) {
                    if (is_array($break) && is_numeric($break['UnitPrice'] ?? null)) {
                        $breaks[] = [(int) ($break['BreakQuantity'] ?? 1), $break['UnitPrice']];
                    }
                }

                $package = trim((string) ($variation['PackageType']['Name'] ?? ''));
                $out[]   = [
                    'merchant'     => self::MERCHANT,
                    'number'       => $number,
                    'maker'        => trim((string) ($product['Manufacturer']['Name'] ?? '')),
                    'maker_number' => trim((string) ($product['ManufacturerProductNumber'] ?? '')),
                    'description'  => trim((string) ($product['Description']['ProductDescription'] ?? '')) . ($package === '' ? '' : ' (' . $package . ')'),
                    'stock'        => (int) ($variation['QuantityAvailableforPackageType'] ?? $product['QuantityAvailable'] ?? 0),
                    'breaks'       => $breaks,
                    'currency'     => $breaks === [] ? '' : $currency,
                    // Lager 28.12. (cost price with tax): Product Information V4 quotes without VAT.
                    'net'          => true,
                    'min'          => max(1, (int) ($variation['MinimumOrderQuantity'] ?? 1)),
                    'mult'         => 1,
                    'url'          => (string) ($product['ProductUrl'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $answer */
    public static function errorText(array $answer): ?string
    {
        foreach (['ErrorMessage', 'detail', 'error_description', 'title', 'error', 'message'] as $key) {
            if (is_string($answer[$key] ?? null) && trim($answer[$key]) !== '') {
                return trim($answer[$key]);
            }
        }

        return null;
    }
}
