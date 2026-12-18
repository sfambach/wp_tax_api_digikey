<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiDigikey\Core\DigikeyBarcode;
use TaxApiDigikey\Core\DigikeyLabelReader;

final class DigikeyScanTest extends TestCase
{
    /** The example of DigiKey's forum post, with real separators (RS 0x1E, GS 0x1D, EOT 0x04). */
    private const LABEL = "[)>\x1E06\x1DPC1,C3,C5-7\x1D1P860010672008\x1D30P732-8660-1-ND\x1DK\x1D1K86761783\x1D10K104669300\x1D9D1437\x1D1T317510011436695\x1D11K1\x1D4LCN\x1DQ1\x1D11ZPICK\x1D12Z5726907\x1D13Z999999\x1D20Z0000000\x1E\x04";

    public function testTheBagLabelNamesMakerAndDigikeyPartAndTheSalesOrder(): void
    {
        $reading = (new DigikeyLabelReader())->read(self::LABEL);

        self::assertNotNull($reading);
        self::assertSame(['digikey', ['860010672008', '732-8660-1-ND'], '1', '86761783'], [$reading->format, $reading->identifiers, $reading->quantity, $reading->order]);
    }

    public function testTheCamerasBarSeparatorReadsTheSame(): void
    {
        $reading = (new DigikeyLabelReader())->read(strtr(self::LABEL, ["\x1E" => '|', "\x1D" => '|']));

        self::assertSame(['860010672008', '732-8660-1-ND'], $reading?->identifiers);
    }

    public function testAnotherDistributorsLabelIsLeftToTheNextReader(): void
    {
        self::assertNull((new DigikeyLabelReader())->read("[)>\x1E06\x1DK4711\x1D1PBC547B\x1DQ10\x1E\x04"));
        self::assertNull((new DigikeyLabelReader())->read('BC547'));
    }

    public function testTheLegacyCodeIsDigitsAndDigikeysAnswerBecomesAReading(): void
    {
        self::assertSame([true, false, false], [DigikeyBarcode::isLegacy('0123456789012345'), DigikeyBarcode::isLegacy('M-12345'), DigikeyBarcode::isLegacy('123456')]);

        $reading = DigikeyBarcode::reading(['DigiKeyPartNumber' => '311-10.0KHRCT-ND', 'ManufacturerPartNumber' => 'RC0805FR-0710KL', 'Quantity' => 100]);
        self::assertSame(['RC0805FR-0710KL', '311-10.0KHRCT-ND'], $reading?->identifiers);
        self::assertSame('100', $reading->quantity);
        self::assertNull(DigikeyBarcode::reading([]));
    }
}
