<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeySearch;
use TaxApiDigikey\Core\PriceBreaks;

/** The fixture follows the v4 schema of DigiKey's documentation (synthetic, cut to the fields the module reads). */
final class DigikeySearchTest extends TestCase
{
    public function testTheRequestCarriesTheTrimmedWords(): void
    {
        self::assertSame(['Keywords' => 'LM317 TO-220', 'Limit' => 10, 'Offset' => 0], DigikeySearch::request('  LM317 TO-220 '));

        $this->expectException(DigikeyApiError::class);
        DigikeySearch::request(' ');
    }

    public function testTheHeadersAskForEuroInGermany(): void
    {
        $headers = DigikeySearch::headers('id', 'tok');

        self::assertSame(['Bearer tok', 'id', 'DE', 'EUR'], [$headers['Authorization'], $headers['X-DIGIKEY-Client-Id'], $headers['X-DIGIKEY-Locale-Site'], $headers['X-DIGIKEY-Locale-Currency']]);
    }

    public function testEveryPackageIsAnOfferWithThePriceOfTheBreakTheQuantityReaches(): void
    {
        $answer = json_decode((string) file_get_contents(__DIR__ . '/fixtures/keyword-bc547c.json'), true);
        $offers = DigikeySearch::offers($answer, 25);

        self::assertCount(2, $offers);
        self::assertSame(['DigiKey', 'BC547CTACT-ND', 'onsemi', 'BC547CTA', 12130, '0.124', 'EUR', 1], [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['price'], $offers[0]['currency'], $offers[0]['min']]);
        self::assertStringContainsString('Cut Tape', $offers[0]['description']);
        // A quantity below the reel's only break gets that break's price; the minimum tells the rest.
        self::assertSame(['0.0301', 2000], [$offers[1]['price'], $offers[1]['min']]);
        self::assertSame('0.19', DigikeySearch::offers($answer, 1)[0]['price']);
    }

    public function testExactMatchesComeFirstAndAreNotRepeated(): void
    {
        $answer                 = json_decode((string) file_get_contents(__DIR__ . '/fixtures/keyword-bc547c.json'), true);
        $answer['ExactMatches'] = [$answer['Products'][0]];

        self::assertCount(2, DigikeySearch::offers($answer, 1));
    }

    public function testAnErrorAnswerIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: The Bearer token is invalid');
        DigikeySearch::offers(['ErrorMessage' => 'The Bearer token is invalid', 'StatusCode' => 401], 1);
    }

    public function testTheTokenAndItsLifetime(): void
    {
        self::assertSame(['abc', 599], DigikeySearch::token(['access_token' => 'abc', 'expires_in' => 599, 'token_type' => 'Bearer']));

        $this->expectException(DigikeyApiError::class);
        DigikeySearch::token(['error' => 'invalid_client']);
    }

    public function testPriceBreaks(): void
    {
        $breaks = [[1, 0.19], [10, '0.124'], [100, 0.0566]];

        self::assertSame('0.19', PriceBreaks::pick($breaks, 9));
        self::assertSame('0.124', PriceBreaks::pick($breaks, 10));
        self::assertSame('0.0566', PriceBreaks::pick($breaks, 5000));
        self::assertSame('5.00', PriceBreaks::pick([[1, 5]], 1));
        self::assertSame('1.50', PriceBreaks::decimal(1.5));
        self::assertNull(PriceBreaks::pick([], 1));
    }
}
