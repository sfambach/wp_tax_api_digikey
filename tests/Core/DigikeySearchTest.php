<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeySearch;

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
        $offers = DigikeySearch::offers($answer);

        self::assertCount(2, $offers);
        self::assertSame(['DigiKey', 'BC547CTACT-ND', 'onsemi', 'BC547CTA', 12130, [[1, 0.19], [10, 0.124], [100, 0.0566]], 'EUR', 1], [$offers[0]['merchant'], $offers[0]['number'], $offers[0]['maker'], $offers[0]['maker_number'], $offers[0]['stock'], $offers[0]['breaks'], $offers[0]['currency'], $offers[0]['min']]);
        // Lager 28.12.: the price comes without VAT, the comparison puts it on.
        self::assertTrue($offers[0]['net']);
        self::assertStringContainsString('Cut Tape', $offers[0]['description']);
        // A quantity below the reel's only break gets that break's price; the minimum tells the rest.
        self::assertSame([[[2000, 0.0301]], 2000], [$offers[1]['breaks'], $offers[1]['min']]);
    }

    public function testExactMatchesComeFirstAndAreNotRepeated(): void
    {
        $answer                 = json_decode((string) file_get_contents(__DIR__ . '/fixtures/keyword-bc547c.json'), true);
        $answer['ExactMatches'] = [$answer['Products'][0]];

        self::assertCount(2, DigikeySearch::offers($answer));
    }

    public function testAnErrorAnswerIsARefusal(): void
    {
        $this->expectExceptionMessage('refused: The Bearer token is invalid');
        DigikeySearch::offers(['ErrorMessage' => 'The Bearer token is invalid', 'StatusCode' => 401]);
    }

    public function testTheTokenAndItsLifetime(): void
    {
        self::assertSame(['abc', 599], DigikeySearch::token(['access_token' => 'abc', 'expires_in' => 599, 'token_type' => 'Bearer']));

        $this->expectException(DigikeyApiError::class);
        DigikeySearch::token(['error' => 'invalid_client']);
    }

}
