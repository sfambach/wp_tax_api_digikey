<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyOAuth;

final class DigikeyOAuthTest extends TestCase
{
    public function testTheGrantPageCarriesClientCallbackAndState(): void
    {
        $url = DigikeyOAuth::authorizeUrl('cid', 'https://www.fambach.net/wp-json/taxmod-digikey/v1/oauth', 'st4te');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringStartsWith('https://api.digikey.com/v1/oauth2/authorize?', $url);
        self::assertSame(['code', 'cid', 'https://www.fambach.net/wp-json/taxmod-digikey/v1/oauth', 'st4te'], [$query['response_type'], $query['client_id'], $query['redirect_uri'], $query['state']]);
    }

    public function testFormsNameTheirGrantType(): void
    {
        self::assertSame('authorization_code', DigikeyOAuth::codeForm('c', 'i', 's', 'r')['grant_type']);
        self::assertSame(['refresh_token', 'rt'], [DigikeyOAuth::refreshForm('rt', 'i', 's')['grant_type'], DigikeyOAuth::refreshForm('rt', 'i', 's')['refresh_token']]);
    }

    public function testTokensEndAfterTheirLifetimes(): void
    {
        $tokens = DigikeyOAuth::tokens(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 599, 'refresh_token_expires_in' => 7776000, 'token_type' => 'Bearer'], 1000);

        self::assertSame(['access' => 'a', 'refresh' => 'r', 'access_ends' => 1599, 'refresh_ends' => 7777000], $tokens);
    }

    public function testAnAnswerWithoutTokenIsARefusal(): void
    {
        $this->expectException(DigikeyApiError::class);
        $this->expectExceptionMessage('invalid_grant');
        DigikeyOAuth::tokens(['error' => 'invalid_grant'], 0);
    }
}
