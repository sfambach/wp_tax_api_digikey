<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyLists;

final class DigikeyListsTest extends TestCase
{
    public function testANewListIsPrivate(): void
    {
        self::assertSame(['ListName' => 'Taxmod 2026-12-18 19:30', 'Source' => 'external', 'ListSettings' => ['Visibility' => 'Private', 'PackagePreference' => 'CutTapeOrTR']], DigikeyLists::create(' Taxmod 2026-12-18 19:30 '));
    }

    public function testRowsBecomePartsInWholePiecesAndBadRowsAreNamed(): void
    {
        [$parts, $refused] = DigikeyLists::parts([
            ['number' => 'BC547CTACT-ND', 'quantity' => '2,5', 'ref' => 'M-50594'],
            ['number' => '', 'quantity' => 3],
            ['number' => 'X', 'quantity' => 0],
        ]);

        self::assertSame([['RequestedPartNumber' => 'BC547CTACT-ND', 'CustomerReference' => 'M-50594', 'Quantities' => [['Quantity' => 3]]]], $parts);
        self::assertSame([['number' => '', 'error' => 'no part number'], ['number' => 'X', 'error' => 'no quantity']], $refused);
    }

    public function testTheListIdComesAsStringOrObject(): void
    {
        self::assertSame(['abc-123', 'def'], [DigikeyLists::listId(['abc-123']), DigikeyLists::listId(['Id' => 'def'])]);
        self::assertSame('https://www.digikey.de/de/mylists/list/abc-123', DigikeyLists::url('abc-123'));

        $this->expectException(DigikeyApiError::class);
        DigikeyLists::listId(['title' => 'Forbidden']);
    }
}
