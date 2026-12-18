<?php declare(strict_types=1);

/**
 * Drives the boundary with the modeller's real vault, limited port and scan engine, WordPress's storage and HTTP replaced by
 * arrays: keys saved sealed, a grant's code turned into sealed tokens, a renewal when the access token runs out, the search
 * on the app's own token, the inbox's fetch and «Fetch this order», a draft into a new MyLists list, the bag labels through
 * the scan engine, and refusals reaching the page. No network, no database: `php scripts/dev/boundary-check.php`.
 */

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$options = [];
$sent    = [];
$answers = [];

function get_option(string $name, mixed $default = false): mixed { global $options; return $options[$name] ?? $default; }
function update_option(string $name, mixed $value, mixed $autoload = null): bool { global $options; $options[$name] = $value; return true; }
function add_option(string $name, mixed $value = '', string $deprecated = '', mixed $autoload = null): bool { return update_option($name, $value); }
function delete_option(string $name): bool { global $options; unset($options[$name]); return true; }
function get_transient(string $name): mixed { return get_option('_t_' . $name); }
function set_transient(string $name, mixed $value, int $expires = 0): bool { return update_option('_t_' . $name, $value); }
function delete_transient(string $name): bool { return delete_option('_t_' . $name); }
function wp_salt(string $scheme = 'auth'): string { return str_repeat('s', 64); }
function sanitize_text_field(string $text): string { return trim(strip_tags($text)); }
function __(string $text, string $domain = 'default'): string { return $text; }
function esc_html__(string $text, string $domain = 'default'): string { return $text; }
function esc_html(string $text): string { return htmlspecialchars($text); }
function current_time(string $type): int|string { return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s'); }
function wp_cache_get(string $key, string $group = ''): mixed { return false; }
function wp_cache_set(string $key, mixed $value, string $group = '', int $expire = 0): bool { return true; }
function wp_cache_delete(string $key, string $group = ''): bool { return true; }
function sanitize_key(string $key): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $key)); }
function wp_date(string $format, ?int $time = null): string { return gmdate($format, $time ?? time()); }
function wp_timezone(): DateTimeZone { return new DateTimeZone('Europe/Berlin'); }
function wp_json_encode(mixed $data): string|false { return json_encode($data); }
function is_wp_error(mixed $thing): bool { return $thing instanceof WP_Error; }
class WP_Error { public function __construct(public string $code = '', public string $message = '') {} }
function wp_remote_request(string $url, array $args): array
{
    global $sent, $answers;
    $sent[] = ['url' => $url] + $args;

    return array_shift($answers) ?? ['response' => ['code' => 500], 'body' => ''];
}
function wp_remote_retrieve_response_code(array $answer): int { return (int) $answer['response']['code']; }
function wp_remote_retrieve_body(array $answer): string { return (string) $answer['body']; }
function wp_remote_retrieve_header(array $answer, string $name): string { return ''; }

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Scan\ScanEngine;
use TaxApiDigikey\Core\DigikeyLabelReader;
use TaxApiDigikey\WordPress\Connection;
use TaxApiDigikey\WordPress\DigikeyBarcodeReader;
use TaxApiDigikey\WordPress\DigikeyClient;
use TaxApiDigikey\WordPress\DigikeySource;
use TaxApiDigikey\WordPress\Plugin;

$failed = 0;
$check  = static function (string $what, bool $ok, string $detail = '') use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
};
$answer  = static fn (mixed $json, int $code = 200): array => ['response' => ['code' => $code], 'body' => (string) json_encode($json)];
$fixture = static fn (string $name): array => json_decode((string) file_get_contents($root . '/tests/Core/fixtures/' . $name), true);
$form    = static function (array $call): array { parse_str((string) $call['body'], $fields); return $fields; };
$last    = static function () use (&$sent): array { return $sent[count($sent) - 1]; };
$back    = 'https://www.fambach.net/wp-json/taxmod-digikey/v1/oauth';

$connection = new Connection();
$check('without keys the purchasing page gets nothing from DigiKey', Plugin::offers(['list' => [['merchant' => 'TME']]], 'BC547') === ['list' => [['merchant' => 'TME']]] && $sent === []);
$connection->app()->save(['client-id', 'client-secret']);
$check('client ID and secret are kept sealed, not as typed', $connection->app()->values() === ['client-id', 'client-secret'] && ! str_contains(serialize($options), 'client-secret'));

// The search needs no grant: the app's own token (2-legged), then the keyword search.
$answers = [$answer(['access_token' => 'app-tok', 'expires_in' => 599]), $answer($fixture('keyword-bc547c.json'))];
$offers  = Plugin::offers(['list' => []], 'BC547C');
$check('a search runs on the app token without a grant', count($offers['list']) === 2 && ($form($sent[0])['grant_type'] ?? '') === 'client_credentials'
    && $sent[1]['headers']['Authorization'] === 'Bearer app-tok' && ! $connection->isConnected(), (string) json_encode($offers));

// Without the grant: inbox, cart and the 1D barcode ask DigiKey nothing.
$before = count($sent);
$check('without a grant the inbox fetches nothing by itself', (new DigikeySource())->interval() === 0);
$cart = Plugin::cart(null, 'DigiKey', [['number' => 'BC547CTACT-ND', 'quantity' => 10]]);
$check('without a grant the cart says so', str_contains((string) ($cart['errors'][0] ?? ''), 'grant access again') && count($sent) === $before);
$check('without a grant the legacy barcode reads nothing', (new DigikeyBarcodeReader())->read('0123456789012345') === null && count($sent) === $before);

// The grant: the code becomes sealed tokens.
$answers = [$answer(['access_token' => 'acc-1', 'refresh_token' => 'ref-1', 'expires_in' => 599, 'refresh_token_expires_in' => 7776000])];
(new DigikeyClient($connection))->connect('grant-code', $back);
$call = $form($last());
$check('the code becomes tokens over v1/oauth2/token with the callback', $connection->isConnected() && $connection->tokens()['access'] === 'acc-1'
    && str_ends_with($last()['url'], '/v1/oauth2/token') && $call['grant_type'] === 'authorization_code' && $call['redirect_uri'] === $back && $call['code'] === 'grant-code');
$check('tokens are sealed in the vault', ! str_contains(serialize($options), 'acc-1') && ! str_contains(serialize($options), 'ref-1'));
$check('with a grant the inbox fetches daily', (new DigikeySource())->interval() === DAY_IN_SECONDS);

// The inbox: one page of orders, one proposal per sales order.
$answers = [$answer($fixture('orders-page.json'))];
$batch   = (new DigikeySource())->fetch(null);
parse_str((string) parse_url($last()['url'], PHP_URL_QUERY), $query);
$check('the first fetch reads a year of orders on the grant', str_contains($last()['url'], '/orderstatus/v4/orders?') && $query['PageSize'] === '25'
    && $last()['headers']['Authorization'] === 'Bearer acc-1' && $last()['headers']['X-DIGIKEY-Client-Id'] === 'client-id'
    && (new DateTimeImmutable($query['StartDate'])) < new DateTimeImmutable('-364 days'));
$check('every sales order comes as a proposal, the cursor is set', count($batch->proposals) === 2 && $batch->proposals[0]->proposal->kind === ProposalKind::Shipped
    && $batch->proposals[0]->proposal->trackingNumbers === ['1Z999AA10123456784'] && $batch->cursor !== null);
$answers = [$answer(['TotalOrders' => 0, 'Orders' => []])];
(new DigikeySource())->fetch($batch->cursor);
parse_str((string) parse_url($last()['url'], PHP_URL_QUERY), $query);
$check('the next fetch starts a month before the last run', $query['StartDate'] === (new DateTimeImmutable('-30 days', new DateTimeZone('Europe/Berlin')))->format('Y-m-d'));

// A running-out access token is renewed first; the refresh token stays when DigiKey sends none.
$times = get_option('taxmod_digikey_token_times');
update_option('taxmod_digikey_token_times', ['access_ends' => time() + 30] + $times);
$answers = [$answer(['access_token' => 'acc-2', 'expires_in' => 599]), $answer($fixture('orders-page.json')['Orders'][0]['SalesOrders'][1])];
$batch   = (new DigikeySource())->search(' 91234999 ');
$check('a running-out token is renewed first, the refresh token kept', $connection->tokens()['access'] === 'acc-2' && $connection->tokens()['refresh'] === 'ref-1'
    && ($form($sent[count($sent) - 2])['grant_type'] ?? '') === 'refresh_token');
$check('«Fetch this order» brings the sales order by its number', count($batch->proposals) === 1 && $batch->proposals[0]->proposal->orderNumber === '91234999'
    && str_ends_with($last()['url'], '/orderstatus/v4/salesorder/91234999') && $last()['headers']['Authorization'] === 'Bearer acc-2');
try {
    (new DigikeySource())->search('W2026');
    $check('a search for something that is no sales order number is refused', false);
} catch (\InvalidArgumentException) {
    $check('a search for something that is no sales order number is refused', true);
}

// The cart: a new private list, then its parts; nothing is ordered.
$answers = [$answer('list-77'), $answer(['p1'])];
$cart    = Plugin::cart(null, 'Digi-Key Electronics', [['number' => 'BC547CTACT-ND', 'quantity' => 10, 'ref' => 'M-50594'], ['number' => '', 'quantity' => 1]]);
$body    = json_decode((string) $last()['body'], true);
$check('a DigiKey draft becomes a new list with its parts', ($cart['cart_key'] ?? '') === 'list-77' && str_ends_with((string) $cart['url'], '/mylists/list/list-77')
    && str_ends_with($sent[count($sent) - 2]['url'], '/mylists/v1/lists') && str_ends_with($last()['url'], '/mylists/v1/lists/list-77/parts')
    && $body[0]['RequestedPartNumber'] === 'BC547CTACT-ND' && $body[0]['Quantities'][0]['Quantity'] === 10 && count($cart['items']) === 2, (string) json_encode($cart));
$check('another merchant\'s draft passes through', Plugin::cart(null, 'Mouser Electronics', []) === null && Plugin::cart(['cart_key' => 'x'], 'DigiKey', []) === ['cart_key' => 'x']);
$check('no ordering endpoint was ever called', array_filter($sent, static fn (array $c): bool => preg_match('#/(ordering|order)/v\d#i', $c['url']) === 1) === []);

// The scan engine with the module's readers: the 2D label locally, the legacy 1D code by DigiKey, once a day.
$engine = ScanEngine::with(['M'], [new DigikeyLabelReader(), new DigikeyBarcodeReader()]);
$before = count($sent);
$label  = $engine->read("[)>\x1E06\x1DPC1,C3\x1D1P860010672008\x1D30P732-8660-1-ND\x1DK\x1D1K86761783\x1DQ1\x1E\x04");
$check('the 2D bag label is read without a call: parts and sales order', $label->format === 'digikey' && $label->identifiers === ['860010672008', '732-8660-1-ND'] && $label->order === '86761783' && count($sent) === $before);
$answers = [$answer(['DigiKeyPartNumber' => '311-10.0KHRCT-ND', 'ManufacturerPartNumber' => 'RC0805FR-0710KL', 'Quantity' => 100])];
$legacy  = $engine->read('0123456789012345');
$check('the legacy 1D code is read by DigiKey', $legacy->identifiers === ['RC0805FR-0710KL', '311-10.0KHRCT-ND'] && $legacy->quantity === '100' && str_ends_with($last()['url'], '/Barcoding/v3/ProductBarcodes/0123456789012345'));
$before = count($sent);
$engine->read('0123456789012345');
$check('the same code again asks DigiKey nothing', count($sent) === $before);
$answers = [$answer(['ErrorMessage' => 'Barcode not found'], 404)];
$check('a code DigiKey does not know goes on as plain text', $engine->read('99999999999999999')->format === 'text');
$check('an EAN stays with the modeller\'s reader and asks DigiKey nothing', $engine->read('4006381333931')->format === 'gtin' && count($sent) === $before + 1);

// A refused refresh token ends the grant; the page says to grant again.
update_option('taxmod_digikey_token_times', ['access_ends' => time() - 1, 'refresh_ends' => time() + 1000]);
$answers = [$answer(['error' => 'invalid_grant'], 400)];
$cart    = Plugin::cart(null, 'DigiKey', [['number' => 'BC547CTACT-ND', 'quantity' => 1]]);
$check('a refused renewal drops the grant and asks to grant again', ! $connection->isConnected() && str_contains((string) ($cart['errors'][0] ?? ''), 'grant access again'), (string) json_encode($cart));
$check('the app keys stay', $connection->app()->values() === ['client-id', 'client-secret']);

echo $failed === 0 ? "boundary-check: green\n" : "boundary-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
