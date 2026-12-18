<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

/**
 * DigiKey's 3-legged OAuth: the account owner grants the app on DigiKey's page, DigiKey sends a code to the callback, the
 * code becomes an access token (about 10 minutes) and a refresh token (about 90 days), and the refresh token renews both.
 * Order status, MyLists and barcodes need this grant; the product search keeps the 2-legged token of the app alone.
 *
 * ```mermaid
 * flowchart LR
 *   A["GET v1/oauth2/authorize"] -->|"code + state"| C["callback /wp-json/taxmod-digikey/v1/oauth"]
 *   C --> T["POST v1/oauth2/token (authorization_code)"] --> S["tokens, sealed"]
 *   S -->|"shortly before the end"| R["POST v1/oauth2/token (refresh_token)"] --> S
 * ```
 *
 * @see https://developer.digikey.com/documentation (OAuth 2.0: 3 Legged Flow)
 */
final class DigikeyOAuth
{
    public const AUTHORIZE = '/v1/oauth2/authorize';

    /** The page on DigiKey where the account owner grants the app. */
    public static function authorizeUrl(string $clientId, string $redirect, string $state): string
    {
        return DigikeySearch::BASE . self::AUTHORIZE . '?' . http_build_query([
            'response_type' => 'code',
            'client_id'     => $clientId,
            'redirect_uri'  => $redirect,
            'state'         => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, string> the form that turns a grant's code into tokens */
    public static function codeForm(#[\SensitiveParameter] string $code, string $clientId, #[\SensitiveParameter] string $secret, string $redirect): array
    {
        return ['code' => $code, 'client_id' => $clientId, 'client_secret' => $secret, 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code'];
    }

    /** @return array<string, string> the form that renews the tokens */
    public static function refreshForm(#[\SensitiveParameter] string $refresh, string $clientId, #[\SensitiveParameter] string $secret): array
    {
        return ['refresh_token' => $refresh, 'client_id' => $clientId, 'client_secret' => $secret, 'grant_type' => 'refresh_token'];
    }

    /**
     * The tokens of a token answer with the times they end (Unix seconds).
     *
     * @param array<string, mixed> $answer
     * @return array{access: string, refresh: string, access_ends: int, refresh_ends: int}
     */
    public static function tokens(array $answer, int $now): array
    {
        $access = trim((string) ($answer['access_token'] ?? ''));

        if ($access === '') {
            throw DigikeyApiError::refused(DigikeySearch::errorText($answer) ?? 'no access token');
        }

        $seconds = static fn (string $key, int $fallback): int => is_numeric($answer[$key] ?? null) ? (int) $answer[$key] : $fallback;

        return [
            'access'       => $access,
            'refresh'      => trim((string) ($answer['refresh_token'] ?? '')),
            'access_ends'  => $now + max(60, $seconds('expires_in', 600)),
            'refresh_ends' => ($in = $seconds('refresh_token_expires_in', 0)) > 0 ? $now + $in : 0,
        ];
    }
}
