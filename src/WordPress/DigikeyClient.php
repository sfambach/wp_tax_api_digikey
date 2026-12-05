<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeySearch;

/**
 * The calls to DigiKey over WordPress HTTP. The access token is kept until shortly before it runs out (10 minutes), a
 * search for an hour per query, so the purchasing page does not ask DigiKey again on every reload (1000 calls a day).
 */
final class DigikeyClient
{
    private const CACHE = 3600;

    public function __construct(private readonly StoredKeys $keys = new StoredKeys())
    {
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see DigikeySearch::offers()}
     */
    public function search(string $query, int $quantity): array
    {
        $body   = DigikeySearch::request($query);
        $cache  = 'taxdigikey_s_' . md5((string) wp_json_encode($body));
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            [$id]     = $this->keys->pair() ?? throw DigikeyApiError::noKey();
            Throttle::before();
            $response = wp_remote_post(DigikeySearch::BASE . DigikeySearch::KEYWORD, [
                'timeout' => 15,
                'headers' => DigikeySearch::headers($id, $this->token()),
                'body'    => (string) wp_json_encode($body),
            ]);
            $answer = self::decoded($response);
            $offers = DigikeySearch::offers($answer, max(1, $quantity));
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return DigikeySearch::offers($answer, max(1, $quantity));
    }

    private function token(): string
    {
        $pair  = $this->keys->pair() ?? throw DigikeyApiError::noKey();
        $cache = 'taxdigikey_t_' . md5($pair[0]);
        $token = get_transient($cache);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        Throttle::before();
        $response        = wp_remote_post(DigikeySearch::BASE . DigikeySearch::TOKEN, [
            'timeout' => 15,
            'body'    => ['client_id' => $pair[0], 'client_secret' => $pair[1], 'grant_type' => 'client_credentials'],
        ]);
        [$token, $lasts] = DigikeySearch::token(self::decoded($response));
        set_transient($cache, $token, $lasts - 30);

        return $token;
    }

    /**
     * @param array<string, mixed>|\WP_Error $response
     * @return array<string, mixed>
     */
    private static function decoded(array|\WP_Error $response): array
    {
        if (is_wp_error($response)) {
            throw DigikeyApiError::unreachable($response->get_error_message());
        }

        $code   = (int) wp_remote_retrieve_response_code($response);
        $answer = json_decode((string) wp_remote_retrieve_body($response), true);

        if (! is_array($answer)) {
            throw DigikeyApiError::unreachable('HTTP ' . $code);
        }

        if ($code >= 400) {
            throw DigikeyApiError::refused(DigikeySearch::errorText($answer) ?? 'HTTP ' . $code);
        }

        return $answer;
    }
}
