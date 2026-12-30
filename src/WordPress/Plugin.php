<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyLabelReader;
use TaxApiDigikey\Core\DigikeyOAuth;
use TaxApiDigikey\Core\DigikeyOrders;

/**
 * The boundary of DigiKey (Stefan 18.12.: «DigiKey komplett», an exception before 1.0):
 *
 * - offers for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6), on the app's own token;
 * - the orders with status and tracking as a source of the inbox (`taxmod_import_sources`, D-965: DigiKey brings its orders,
 *   mail only the status);
 * - a purchase draft into a new MyLists list as the cart (`taxmod_supplier_cart`; nothing is ordered here);
 * - the bag labels for the scan engine (`taxmod_scan_readers`, D-1789): the 2D label read locally, the legacy 1D code by DigiKey;
 * - the tab «DigiKey» under Logistik › Einstellungen › Module: keys, the account's grant (3-legged OAuth), the callback
 *   address to enter at DigiKey, a test search.
 *
 * The grant comes back to the REST route `taxmod-digikey/v1/oauth` — fixed with DigiKey as
 * https://www.fambach.net/wp-json/taxmod-digikey/v1/oauth.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class Plugin
{
    public const VERSION = '0.0.6';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     * StoredSecrets and the limited port (D-1713), module tabs (D-1741), the scan engine with module readers (D-1789).
     */
    public const MIN_MODELLER = '0.2.412';
    public const TAB          = 'digikey';
    public const REST_SPACE   = 'taxmod-digikey/v1';
    public const REST_ROUTE   = '/oauth';
    private const CONNECT     = 'taxapidigikey_connect';
    private const STATE       = 'taxdigikey_state_';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapidigikey', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-digikey.php')) . '/languages');

            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod DigiKey:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapidigikey'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 4);
            add_filter('taxmod_supplier_cart', [self::class, 'cart'], 10, 3);
            add_filter('taxmod_import_sources', static fn (array $sources): array => [...$sources, new DigikeySource()]);
            // D-965: the API brings new DigiKey orders and their prices; mail is left the status. The table keys platforms in lower case.
            add_filter('taxmod_import_duties', static function (array $rows): array {
                $platform        = mb_strtolower(DigikeyOrders::PLATFORM);
                $rows[$platform] = array_replace($rows[$platform] ?? [], ['orders' => self::TAB, 'prices' => self::TAB]);

                return $rows;
            });
            add_filter('taxmod_scan_readers', static fn (mixed $readers): array => [...(is_array($readers) ? $readers : []), new DigikeyLabelReader(), new DigikeyBarcodeReader()]);
            add_filter('taxmod_config_tabs', static fn (array $tabs): array => $tabs + [self::TAB => [
                'title'   => 'DigiKey',
                'version' => self::VERSION,
                'guide'   => self::guide(...),
                'render'  => static fn (): string => self::render(),
                'save'    => static fn (array $post): bool => self::save($post),
            ]], 30);
            add_action('admin_post_' . self::CONNECT, ListPage::acting(static fn (): string => self::connect()));
            add_action('rest_api_init', static fn () => register_rest_route(self::REST_SPACE, self::REST_ROUTE, [
                'methods'             => 'GET',
                'callback'            => static fn (\WP_REST_Request $request): never => self::comeBack($request),
                // DigiKey's browser redirect carries no WordPress nonce; the one-time `state` of the grant stands in for it.
                'permission_callback' => '__return_true',
            ]));
        });
    }

    /**
     * Stefan 30.12. «habe als Shop nur TME ausgewiesen, dann sollte er auch nur TME suchen», for every shop: Taxmod Stock names the shops it asks
     * (fourth argument of `taxmod_supplier_offers`, the firms' names, e.g. «DigiKey Germany»); none named asks every shop.
     *
     * @param list<mixed> $shops
     */
    public static function asked(array $shops, string $merchant): bool
    {
        // Prüftor 30.12.: the firms are named «Digi-Key Electronics», «Farnell (element14)», «TME Germany» — the firm's first
        // words, without spaces and signs, are the shop's name («Mousertronic» is not «Mouser»).
        $merchant = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($merchant));

        foreach ($shops as $shop) {
            $joined = '';

            foreach (preg_split('/[^a-z0-9]+/', mb_strtolower((string) $shop), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $joined .= $word;

                if ($merchant !== '' && $joined === $merchant) {
                    return true;
                }
            }
        }

        return $shops === [];
    }

    /**
     * DigiKey's offers appended to those of other suppliers; without keys there are none, on a refusal the reason goes
     * along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query, mixed $quantity = 1, mixed $shops = []): array
    {
        $offers     = is_array($offers) ? $offers : [];

        if (! self::asked(is_array($shops) ? $shops : [], \TaxApiDigikey\Core\DigikeySearch::MERCHANT)) {
            return $offers;
        }
        $connection = new Connection();

        if ($connection->app()->values() === null) {
            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...(new DigikeyClient($connection))->search($query)];
        } catch (DigikeyApiError $e) {
            $offers['errors']['DigiKey'] = self::message($e);
        }

        return $offers;
    }

    /**
     * `taxmod_supplier_cart`: the rows of a draft of «DigiKey …» into a new MyLists list. Another merchant's draft, or an answer
     * already given, passes through; without the grant the answer says so. Nothing is ordered (Stefan orders at DigiKey).
     *
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return mixed null (not DigiKey) or array{cart_key?, url?, items?, errors: list<string>}
     */
    public static function cart(mixed $answer, string $merchant, array $rows): mixed
    {
        $name = mb_strtolower(trim($merchant));

        if ($answer !== null || preg_match('/^digi-?key(?![\p{L}\p{N}])/u', $name) !== 1) {
            return $answer;
        }

        $connection = new Connection();

        if ($connection->app()->values() === null || ! $connection->isConnected()) {
            return ['errors' => [self::message(DigikeyApiError::notConnected())]];
        }

        try {
            return (new DigikeyClient($connection))->cart('Taxmod ' . wp_date('Y-m-d H:i'), $rows);
        } catch (DigikeyApiError $e) {
            return ['errors' => [self::message($e)]];
        }
    }

    /** The keys (never shown again once stored), the grant and a test search, which writes nothing. */
    private static function render(): string
    {
        $connection = new Connection();
        $app        = $connection->app();
        $html       = '<h3>' . esc_html__('API', 'taxapidigikey') . '</h3>';

        if ($app->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored keys no longer open — the salts in wp-config.php changed. Enter them again.', 'taxapidigikey') . '</p></div>';
        }

        $placeholder = $app->isStored() ? __('stored — leave empty to keep it', 'taxapidigikey') : '';
        $rows        = $app->fromConstant()
            ? [['label' => __('Client ID', 'taxapidigikey'), 'control' => esc_html__('from TAXDIGIKEY_CLIENT_ID and TAXDIGIKEY_CLIENT_SECRET in wp-config.php', 'taxapidigikey')]]
            : [
                ['label' => __('Client ID', 'taxapidigikey'), 'control' => ListPage::field(InputKind::Secret, 'taxapidigikey_id', '', ['id' => 'taxapidigikey_id', 'size' => 40, 'placeholder' => $placeholder]), 'for' => 'taxapidigikey_id'],
                ['label' => __('Client secret', 'taxapidigikey'), 'control' => ListPage::field(InputKind::Secret, 'taxapidigikey_secret', '', ['id' => 'taxapidigikey_secret', 'size' => 40, 'placeholder' => $placeholder]), 'for' => 'taxapidigikey_secret', 'hint' => __('From developer.digikey.com › My Apps: the production app with Product Information V4, Order Status, MyLists and Barcode. Both are stored encrypted.', 'taxapidigikey')],
                ...($app->isStored() ? [['label' => __('Delete the stored keys', 'taxapidigikey'), 'control' => ListPage::field(InputKind::Flag, 'taxapidigikey_forget')]] : []),
            ];

        $ends  = $connection->times()['refresh_ends'];
        $grant = $connection->isConnected()
            ? ($ends > 0
                /* translators: %s: date the grant ends */
                ? sprintf(__('Granted until %s; it renews itself on every use.', 'taxapidigikey'), ListPage::date($ends))
                : __('Granted.', 'taxapidigikey'))
            : __('No account has granted access yet: orders, lists and barcodes need it, the search does not.', 'taxapidigikey');

        $rows[] = ['label' => __('Access', 'taxapidigikey'), 'control' => esc_html($grant) . ($app->values() === null ? '' : ' ' . ListPage::button(
            $connection->isConnected() ? __('Grant again', 'taxapidigikey') : __('Grant access', 'taxapidigikey'),
            wp_nonce_url(admin_url('admin-post.php?action=' . self::CONNECT), self::CONNECT),
            icon: 'admin-network'
        ))];
        $rows[] = ['label' => __('Callback URL', 'taxapidigikey'), 'control' => '<code>' . esc_html(self::returnUrl()) . '</code>', 'hint' => __('Enter this address as the OAuth callback of the app at developer.digikey.com; DigiKey sends the grant back to it.', 'taxapidigikey')];

        if ($connection->isConnected()) {
            $rows[] = ['label' => __('Withdraw the grant', 'taxapidigikey'), 'control' => ListPage::field(InputKind::Flag, 'taxapidigikey_disconnect')];
        }

        $html .= ListPage::settings($rows);

        $query = isset($_GET['taxapidigikey_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapidigikey_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapidigikey') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547' : $query, ['id' => 'taxapidigikey_test', 'placeholder' => 'BC547C']) . ' '
            . ListPage::button(__('Search', 'taxapidigikey'), action: 'taxapidigikey-test') . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapidigikey-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-digikey.php'), [], self::VERSION, true);

        if ($query === '' || $app->values() === null) {
            return $html;
        }

        try {
            $offers = (new DigikeyClient($connection))->search($query);
        } catch (DigikeyApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = [];

        foreach (array_slice($offers, 0, 5) as $offer) {
            $rows[] = [$offer['url'] === '' ? esc_html($offer['number']) : \Taxmod\WordPress\Admin\Link::to($offer['url'], $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html($offer['description']),
                esc_html((string) $offer['stock']), esc_html(self::breaks($offer))];
        }

        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('DigiKey no.', 'taxapidigikey')], [__('Maker', 'taxapidigikey')], [__('Description', 'taxapidigikey')],
            [__('In stock', 'taxapidigikey')], [__('Price breaks', 'taxapidigikey')]], $rows, __('Nothing found.', 'taxapidigikey'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the keys are sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool
    {
        $connection = new Connection();
        $app        = $connection->app();

        if (! empty($post['taxapidigikey_disconnect'])) {
            $connection->disconnect();
        }

        if ($app->fromConstant()) {
            return true;
        }

        if (! empty($post['taxapidigikey_forget'])) {
            $app->forget();
            $connection->disconnect();

            return true;
        }

        $text = static fn (string $name): string => is_string($post[$name] ?? null) ? trim(sanitize_text_field($post[$name])) : '';
        $app->save([$text('taxapidigikey_id'), $text('taxapidigikey_secret')]);

        return $app->values() !== null;
    }

    /** Off to DigiKey, where the account owner grants the app; the state stands in for the nonce on the way back. */
    private static function connect(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('You may not change the DigiKey connection.', 'taxapidigikey'));
        }

        check_admin_referer(self::CONNECT);
        [$id] = (new Connection())->app()->values() ?? ListPage::fail(self::message(DigikeyApiError::noKey()));
        $state = wp_generate_password(32, false);
        set_transient(self::STATE . hash('sha256', $state), get_current_user_id(), 15 * MINUTE_IN_SECONDS);

        // DigiKey's own host, which wp_safe_redirect would refuse.
        wp_redirect(DigikeyOAuth::authorizeUrl($id, self::returnUrl(), $state));
        exit;
    }

    /**
     * DigiKey sends the owner back to the REST route with `code` and `state`. The REST request carries no login nonce, so the
     * state — made for one user, used once, 15 minutes — says who started the grant; that user must still be allowed.
     */
    private static function comeBack(\WP_REST_Request $request): never
    {
        $state = sanitize_text_field((string) $request->get_param('state'));
        $code  = sanitize_text_field((string) $request->get_param('code'));
        $key   = self::STATE . hash('sha256', $state);
        $user  = $state === '' ? 0 : (int) get_transient($key);
        delete_transient($key);

        if ($user < 1 || ! user_can($user, \Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('This answer from DigiKey does not belong to a grant started here. Please grant access again under Logistik › Einstellungen › DigiKey.', 'taxapidigikey'), self::settingsUrl());
        }

        wp_set_current_user($user);

        if ($code === '') {
            ListPage::fail(__('DigiKey sent no code — the grant was declined or cancelled.', 'taxapidigikey'), self::settingsUrl());
        }

        try {
            (new DigikeyClient(new Connection()))->connect($code, self::returnUrl());
        } catch (DigikeyApiError $e) {
            ListPage::fail(self::message($e), self::settingsUrl());
        }

        wp_safe_redirect(self::settingsUrl());
        exit;
    }

    /** The callback address registered at DigiKey (fixed: https://www.fambach.net/wp-json/taxmod-digikey/v1/oauth). */
    private static function returnUrl(): string
    {
        return rest_url(self::REST_SPACE . self::REST_ROUTE);
    }

    private static function settingsUrl(): string
    {
        return \Taxmod\WordPress\Admin\SettingsScreen::tabUrl(self::TAB);
    }

    public static function message(DigikeyApiError $e): string
    {
        return match ($e->reason) {
            'no_key'        => __('No DigiKey keys stored.', 'taxapidigikey'),
            'not_connected' => __('No DigiKey account has granted access, or the grant ran out: grant access again (Logistik › Einstellungen › DigiKey).', 'taxapidigikey'),
            'empty_query'   => __('Nothing to search for.', 'taxapidigikey'),
            'busy'          => __('Too many calls just now; the supplier is left alone for a minute.', 'taxapidigikey'),
            /* translators: %s: the calls allowed per day */
            'day_used'      => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapidigikey'), $e->detail),
            /* translators: %s: DigiKey's message */
            'refused'       => sprintf(__('DigiKey refused: %s', 'taxapidigikey'), $e->detail),
            /* translators: %s: the transport error */
            default         => sprintf(__('DigiKey not reachable: %s', 'taxapidigikey'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('At developer.digikey.com, create a production app with Product Information V4, Order Status, MyLists and Barcode, and enter the callback URL shown under «API» as its OAuth callback.', 'taxapidigikey') . '</li><li>'
            . esc_html__('Enter its client ID and client secret under «API» and save; the test search works from here on.', 'taxapidigikey') . '</li><li>'
            . esc_html__('Click «Grant access» and sign in at DigiKey with the account that orders; you come back here.', 'taxapidigikey') . '</li></ol><p>'
            . esc_html__('Then: the purchasing page shows DigiKey offers per position (euro, Germany, kept an hour); the inbox brings DigiKey orders with status and tracking once a day, «Fetch this order» one by its sales order number; «Put into the cart at DigiKey» makes a new list in myLists — nothing is ordered from here; a scan of a DigiKey bag label finds the part.', 'taxapidigikey') . '</p>';
    }

    /**
     * The breaks as read, «from quantity: price» — which one applies the purchasing page decides for the quantity bought.
     *
     * @param array<string, mixed> $offer
     */
    private static function breaks(array $offer): string
    {
        $breaks = array_map(static fn (array $b): string => $b[0] . ': ' . $b[1], (array) ($offer['breaks'] ?? []));

        return $breaks === [] ? '—' : implode(' · ', $breaks) . ' ' . $offer['currency'];
    }
}
