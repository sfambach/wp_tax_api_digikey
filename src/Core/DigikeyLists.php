<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * DigiKey's MyLists API v1 as the cart of a purchase draft (Stefan 18.12.: «MyLists als Warenkorb, wie Mouser»): a new
 * private list with the draft's rows, which he opens at DigiKey and orders from himself. Nothing is ordered here.
 *
 * ```mermaid
 * flowchart LR
 *   D["draft rows: number, quantity, mark"] --> C["POST mylists/v1/lists"] --> I["list id"]
 *   I --> A["POST mylists/v1/lists/{id}/parts"] --> U["digikey.de/…/mylists/list/{id}"]
 * ```
 *
 * @see https://developer.digikey.com/products/mylists
 */
final class DigikeyLists
{
    public const LISTS = '/mylists/v1/lists';

    /** @return array<string, mixed> the body that creates a private list */
    public static function create(string $name): array
    {
        $name = trim($name);

        if ($name === '') {
            throw DigikeyApiError::emptyQuery();
        }

        return ['ListName' => mb_substr($name, 0, 80), 'Source' => 'external', 'ListSettings' => ['Visibility' => 'Private', 'PackagePreference' => 'CutTapeOrTR']];
    }

    /** The list id DigiKey answers a new list with: a bare JSON string (handed on as `[id]`), or an object with `Id`. */
    public static function listId(mixed $answer): string
    {
        $id = is_array($answer) ? (string) (is_scalar($answer[0] ?? null) ? $answer[0] : ($answer['Id'] ?? $answer['ListId'] ?? '')) : (string) $answer;
        $id = trim($id, " \"\n\r\t");

        if ($id === '' || preg_match('/^[A-Za-z0-9\-_]+$/', $id) !== 1) {
            throw DigikeyApiError::refused(is_array($answer) ? (DigikeySearch::errorText($answer) ?? 'no list id') : 'no list id');
        }

        return $id;
    }

    /**
     * The parts of a draft: whole pieces only (DigiKey counts no fractions), rows without number or quantity left out and named.
     *
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return array{0: list<array<string, mixed>>, 1: list<array{number: string, error: string}>} parts, refused rows
     */
    public static function parts(array $rows): array
    {
        $parts   = [];
        $refused = [];

        foreach ($rows as $row) {
            $number   = trim((string) ($row['number'] ?? ''));
            $typed    = DecimalText::typed((string) ($row['quantity'] ?? ''));
            $quantity = $typed === null ? 0 : (int) ceil((float) $typed);

            if ($number === '' || $quantity < 1) {
                $refused[] = ['number' => $number, 'error' => $number === '' ? 'no part number' : 'no quantity'];

                continue;
            }

            $parts[] = [
                'RequestedPartNumber' => $number,
                'CustomerReference'   => mb_substr(trim((string) ($row['ref'] ?? '')), 0, 48),
                'Quantities'          => [['Quantity' => $quantity]],
            ];
        }

        return [$parts, $refused];
    }

    /** Where he opens the list at DigiKey. */
    public static function url(string $id): string
    {
        return 'https://www.digikey.de/de/mylists/list/' . rawurlencode($id);
    }
}
