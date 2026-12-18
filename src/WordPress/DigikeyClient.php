<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use DateTimeImmutable;
use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Scan\ScanReading;
use Taxmod\WordPress\Http\WpHttpTransport;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyBarcode;
use TaxApiDigikey\Core\DigikeyLists;
use TaxApiDigikey\Core\DigikeyOAuth;
use TaxApiDigikey\Core\DigikeyOrders;
use TaxApiDigikey\Core\DigikeySearch;

/**
 * The calls to DigiKey over the modeller's limited port (D-1713), one budget for all of DigiKey's APIs.
 *
 * - The product search runs on the app's own token (2-legged), kept until shortly before it ends; a search an hour per query.
 * - Order status, MyLists and barcodes run on the account's grant (3-legged): the access token is renewed with the refresh
 *   token shortly before it ends, and the new pair is sealed again.
 */
final class DigikeyClient
{
    private const CACHE         = 3600;
    private const ORDER_CACHE   = 600;
    private const BARCODE_CACHE = 86400;
    /** Renew the access token this long before its end. */
    private const EARLY = 60;
    /** Pages of the order history read in one run at most (25 orders each). */
    private const MAX_PAGES = 20;

    private readonly HttpTransport $transport;

    public function __construct(private readonly Connection $connection, ?HttpTransport $transport = null)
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
            [$id]   = $this->connection->app()->values() ?? throw DigikeyApiError::noKey();
            $answer = self::decoded($this->transport->send(new HttpRequest('POST', DigikeySearch::BASE . DigikeySearch::KEYWORD, DigikeySearch::headers($id, $this->appToken()), (string) wp_json_encode($body))));
            $offers = DigikeySearch::offers($answer);
            set_transient($cache, $answer, self::CACHE);

            return $offers;
        }

        return DigikeySearch::offers($answer);
    }

    /** Turns the code of a grant into tokens and keeps them sealed. */
    public function connect(#[\SensitiveParameter] string $code, string $redirect): void
    {
        [$id, $secret] = $this->connection->app()->values() ?? throw DigikeyApiError::noKey();
        $this->connection->keep(DigikeyOAuth::tokens($this->tokenCall(DigikeyOAuth::codeForm($code, $id, $secret, $redirect)), time()));
    }

    /**
     * The sales orders entered between two days, newest pages first as DigiKey gives them.
     *
     * @return list<IncomingProposal>
     */
    public function orders(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $proposals = [];

        for ($page = 1, $seen = 0; $page <= self::MAX_PAGES; $page++) {
            $answer = DigikeyOrders::page($this->authorized('GET', DigikeyOrders::SEARCH . '?' . http_build_query(DigikeyOrders::query($from, $to, $page), '', '&')));

            foreach ($answer['orders'] as $order) {
                $proposals = [...$proposals, ...DigikeyOrders::proposals($order)];
            }

            $seen += count($answer['orders']);

            if ($answer['orders'] === [] || $seen >= $answer['total']) {
                break;
            }
        }

        return $proposals;
    }

    /** One sales order, kept ten minutes so the inbox's search and a second look ask once. */
    public function salesOrder(string $number): ?IncomingProposal
    {
        $number = trim($number);
        $cache  = 'taxdigikey_o_' . md5($number);
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            $answer = $this->authorized('GET', DigikeyOrders::SALES_ORDER . rawurlencode($number));
            set_transient($cache, $answer, self::ORDER_CACHE);
        }

        return DigikeyOrders::proposal($answer);
    }

    /**
     * A new private list with the draft's rows — the cart for `taxmod_supplier_cart`. Nothing is ordered.
     *
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return array{cart_key: string, url: string, items: list<array{number: string, error?: string}>, errors: list<string>}
     */
    public function cart(string $name, array $rows): array
    {
        [$parts, $refused] = DigikeyLists::parts($rows);

        if ($parts === []) {
            throw DigikeyApiError::emptyQuery();
        }

        $id = DigikeyLists::listId($this->authorized('POST', DigikeyLists::LISTS, DigikeyLists::create($name), raw: true));
        $this->authorized('POST', DigikeyLists::LISTS . '/' . rawurlencode($id) . '/parts', $parts, raw: true);

        return [
            'cart_key' => $id,
            'url'      => DigikeyLists::url($id),
            'items'    => [...array_map(static fn (array $part): array => ['number' => (string) $part['RequestedPartNumber']], $parts), ...$refused],
            'errors'   => [],
        ];
    }

    /** A legacy 1D bag code as DigiKey reads it; null when DigiKey does not know it. Kept a day, an unknown code too. */
    public function barcode(string $code): ?ScanReading
    {
        $code   = trim($code);
        $cache  = 'taxdigikey_b_' . md5($code);
        $answer = get_transient($cache);

        if (! is_array($answer)) {
            try {
                $answer = $this->authorized('GET', DigikeyBarcode::PRODUCT . rawurlencode($code));
            } catch (DigikeyApiError $e) {
                if ($e->reason !== 'refused') {
                    throw $e;
                }

                $answer = [];
            }

            set_transient($cache, $answer, self::BARCODE_CACHE);
        }

        return DigikeyBarcode::reading($answer);
    }

    /**
     * A call on the account's grant.
     *
     * @param array<mixed>|null $body JSON body
     * @return array<mixed> the decoded answer; with `raw` a bare JSON string comes back as `[value]`
     */
    private function authorized(string $method, string $path, ?array $body = null, bool $raw = false): array
    {
        [$id] = $this->connection->app()->values() ?? throw DigikeyApiError::noKey();
        $response = $this->transport->send(new HttpRequest($method, DigikeySearch::BASE . $path, DigikeySearch::headers($id, $this->session()), $body === null ? '' : (string) wp_json_encode($body)));

        if ($raw && $response->status < 400) {
            $decoded = json_decode($response->body, true);

            return is_array($decoded) ? $decoded : [$decoded ?? trim($response->body)];
        }

        return self::decoded($response);
    }

    /** The access token of the grant, renewed shortly before it ends. */
    private function session(): string
    {
        $tokens = $this->connection->tokens() ?? throw DigikeyApiError::notConnected();

        if ($tokens['access_ends'] - self::EARLY > time()) {
            return $tokens['access'];
        }

        if ($tokens['refresh'] === '' || ($tokens['refresh_ends'] > 0 && $tokens['refresh_ends'] <= time())) {
            throw DigikeyApiError::notConnected();
        }

        [$id, $secret] = $this->connection->app()->values() ?? throw DigikeyApiError::noKey();

        try {
            $renewed = DigikeyOAuth::tokens($this->tokenCall(DigikeyOAuth::refreshForm($tokens['refresh'], $id, $secret)), time());
        } catch (DigikeyApiError $e) {
            // A refused refresh token will not open again: the grant is gone, the tab says «grant access again».
            if ($e->reason === 'refused') {
                $this->connection->disconnect();

                throw DigikeyApiError::notConnected();
            }

            throw $e;
        }

        $renewed['refresh'] = $renewed['refresh'] !== '' ? $renewed['refresh'] : $tokens['refresh'];
        $renewed['refresh_ends'] = $renewed['refresh_ends'] > 0 ? $renewed['refresh_ends'] : $tokens['refresh_ends'];
        $this->connection->keep($renewed);

        return $renewed['access'];
    }

    /** The app's own token (2-legged) for the product search. */
    private function appToken(): string
    {
        $pair  = $this->connection->app()->values() ?? throw DigikeyApiError::noKey();
        $cache = 'taxdigikey_t_' . md5($pair[0]);
        $token = get_transient($cache);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        [$token, $lasts] = DigikeySearch::token($this->tokenCall(['client_id' => $pair[0], 'client_secret' => $pair[1], 'grant_type' => 'client_credentials']));
        set_transient($cache, $token, $lasts - 30);

        return $token;
    }

    /**
     * @param array<string, string> $form
     * @return array<string, mixed>
     */
    private function tokenCall(#[\SensitiveParameter] array $form): array
    {
        return self::decoded($this->transport->send(new HttpRequest('POST', DigikeySearch::BASE . DigikeySearch::TOKEN, ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], http_build_query($form, '', '&'))));
    }

    /** @return array<string, mixed> */
    private static function decoded(HttpResponse $response): array
    {
        $answer = $response->json();

        if ($response->status >= 400) {
            throw DigikeyApiError::refused(DigikeySearch::errorText($answer) ?? 'HTTP ' . $response->status);
        }

        if ($answer === []) {
            throw DigikeyApiError::unreachable('HTTP ' . $response->status);
        }

        return $answer;
    }
}
