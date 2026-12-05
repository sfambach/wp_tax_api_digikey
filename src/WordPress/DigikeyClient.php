<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeySearch;

/**
 * The calls to DigiKey over the modeller's limited port (D-1713). The access token is kept until shortly before it runs
 * out (10 minutes), a search for an hour per query, so the purchasing page does not ask DigiKey again on every reload.
 */
final class DigikeyClient
{
    private const CACHE = 3600;

    private readonly HttpTransport $transport;

    public function __construct(private readonly StoredSecrets $keys, ?HttpTransport $transport = null)
    {
        // D-1713: the supplier's limits on the modeller's port; no brake of the module's own.
        $this->transport = $transport ?? WpHttpTransport::limited(
            static fn (string $reason): \Throwable => DigikeyApiError::unreachable($reason),
            CallLimit::perSecond('digikey', 2, 1000),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? DigikeyApiError::dayUsed($limit->perDay) : DigikeyApiError::busy(),
            timeout: 15,
        );
    }

    /**
     * @return list<array<string, mixed>> offers, see {@see DigikeySearch::offers()}
     */
    public function search(string $query): array
    {
        $body   = DigikeySearch::request($query);
        $cache  = 'taxdigikey_s_' . md5((string) wp_json_encode($body));
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            [$id]   = $this->keys->values() ?? throw DigikeyApiError::noKey();
            $answer = self::decoded($this->transport->send(new HttpRequest('POST', DigikeySearch::BASE . DigikeySearch::KEYWORD, DigikeySearch::headers($id, $this->token()), (string) wp_json_encode($body))));
            $offers = DigikeySearch::offers($answer);
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return DigikeySearch::offers($answer);
    }

    private function token(): string
    {
        $pair  = $this->keys->values() ?? throw DigikeyApiError::noKey();
        $cache = 'taxdigikey_t_' . md5($pair[0]);
        $token = get_transient($cache);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        $form            = http_build_query(['client_id' => $pair[0], 'client_secret' => $pair[1], 'grant_type' => 'client_credentials'], '', '&');
        [$token, $lasts] = DigikeySearch::token(self::decoded($this->transport->send(new HttpRequest('POST', DigikeySearch::BASE . DigikeySearch::TOKEN, ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], $form))));
        set_transient($cache, $token, $lasts - 30);

        return $token;
    }

    /** @return array<string, mixed> */
    private static function decoded(HttpResponse $response): array
    {
        $answer = $response->json();

        if ($answer === []) {
            throw DigikeyApiError::unreachable('HTTP ' . $response->status);
        }

        if ($response->status >= 400) {
            throw DigikeyApiError::refused(DigikeySearch::errorText($answer) ?? 'HTTP ' . $response->status);
        }

        return $answer;
    }
}
