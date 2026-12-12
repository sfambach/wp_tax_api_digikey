<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiDigikey\Core\DigikeyApiError;

/**
 * The boundary: a tab on the modeller's Configuration page with client ID, client secret and a test search, and the
 * search as offers for the purchasing page of Taxmod Stock (filter `taxmod_supplier_offers`, D-1027 E6), beside those of
 * Mouser, Farnell, TME and LCSC.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class Plugin
{
    public const VERSION = '0.0.2';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    public const MIN_MODELLER = '0.2.343';
    public const TAB     = 'digikey';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapidigikey', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-digikey.php')) . '/languages');

            // D-1501: ListPage::field from 0.2.174; D-1661: ListPage::button with `action` from 0.2.304; D-1713 limits + StoredSecrets from 0.2.343.
            if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod DigiKey:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later.', 'taxapidigikey'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 2);
            add_filter('taxmod_config_tabs', static fn (array $tabs): array => $tabs + [self::TAB => [
                'title'   => 'DigiKey',
                'version' => self::VERSION,
                'guide'   => self::guide(...),
                'render'  => static fn (): string => self::render(),
                'save'    => static fn (array $post): bool => self::save($post),
            ]], 30);
        });
    }

    /**
     * DigiKey's offers appended to those of other suppliers; without keys there are none, on a refusal the reason goes
     * along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query): array
    {
        $offers = is_array($offers) ? $offers : [];

        if ((self::keys())->values() === null) {
            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...(new DigikeyClient(self::keys()))->search($query)];
        } catch (DigikeyApiError $e) {
            $offers['errors']['DigiKey'] = self::message($e);
        }

        return $offers;
    }

    /** The keys (never shown again once stored) and a test search, which writes nothing. */
    private static function render(): string
    {
        $keys = self::keys();
        $html = '<h3>' . esc_html__('API', 'taxapidigikey') . '</h3>';

        if ($keys->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored keys no longer open — the salts in wp-config.php changed. Enter them again.', 'taxapidigikey') . '</p></div>';
        }

        $placeholder = $keys->isStored() ? __('stored — leave empty to keep it', 'taxapidigikey') : '';
        $html       .= $keys->fromConstant()
            ? '<p>' . esc_html__('The keys come from TAXDIGIKEY_CLIENT_ID and TAXDIGIKEY_CLIENT_SECRET in wp-config.php.', 'taxapidigikey') . '</p>'
            : '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="taxapidigikey_id">' . esc_html__('Client ID', 'taxapidigikey') . '</label></th><td>'
                . ListPage::field(InputKind::Secret, 'taxapidigikey_id', '', ['id' => 'taxapidigikey_id', 'size' => 40, 'placeholder' => $placeholder]) . '</td></tr>'
                . '<tr><th scope="row"><label for="taxapidigikey_secret">' . esc_html__('Client secret', 'taxapidigikey') . '</label></th><td>'
                . ListPage::field(InputKind::Secret, 'taxapidigikey_secret', '', ['id' => 'taxapidigikey_secret', 'size' => 40, 'placeholder' => $placeholder])
                . '<p class="description">' . esc_html__('From developer.digikey.com › My Apps: a production app with «Product Information V4». Both are stored encrypted.', 'taxapidigikey') . '</p>'
                . ($keys->isStored() ? '<p><label>' . ListPage::field(InputKind::Flag, 'taxapidigikey_forget') . ' ' . esc_html__('Delete the stored keys', 'taxapidigikey') . '</label></p>' : '')
                . '</td></tr></tbody></table>';

        $query = isset($_GET['taxapidigikey_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapidigikey_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapidigikey') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547' : $query, ['id' => 'taxapidigikey_test', 'placeholder' => 'BC547C']) . ' '
            . ListPage::button(__('Search', 'taxapidigikey'), action: 'taxapidigikey-test') . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapidigikey-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-digikey.php'), [], self::VERSION, true);

        if ($query === '' || $keys->values() === null) {
            return $html;
        }

        try {
            $offers = (new DigikeyClient($keys))->search($query);
        } catch (DigikeyApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = [];

        foreach (array_slice($offers, 0, 5) as $offer) {
            $rows[] = [$offer['url'] === '' ? esc_html($offer['number']) : \Taxmod\WordPress\Admin\Link::to($offer['url'], $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html($offer['description']),
                esc_html((string) $offer['stock']), esc_html(self::breaks($offer))];
        }

        return $html . ListPage::grid([[__('DigiKey no.', 'taxapidigikey')], [__('Maker', 'taxapidigikey')], [__('Description', 'taxapidigikey')],
            [__('In stock', 'taxapidigikey')], [__('Price breaks', 'taxapidigikey')]], $rows, __('Nothing found.', 'taxapidigikey'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the keys are sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool
    {
        $keys = self::keys();

        if ($keys->fromConstant()) {
            return true;
        }

        if (! empty($post['taxapidigikey_forget'])) {
            $keys->forget();

            return true;
        }

        $text = static fn (string $name): string => is_string($post[$name] ?? null) ? trim(sanitize_text_field($post[$name])) : '';
        $keys->save([$text('taxapidigikey_id'), $text('taxapidigikey_secret')]);

        return $keys->values() !== null;
    }

    private static function message(DigikeyApiError $e): string
    {
        return match ($e->reason) {
            'no_key'      => __('No DigiKey keys stored.', 'taxapidigikey'),
            'empty_query' => __('Nothing to search for.', 'taxapidigikey'),
            /* translators: %s: the calls allowed per day */
            'busy'        => __('Too many calls just now; the supplier is left alone for a minute.', 'taxapidigikey'),
            'day_used'    => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapidigikey'), $e->detail),
            /* translators: %s: DigiKey's message */
            'refused'     => sprintf(__('DigiKey refused: %s', 'taxapidigikey'), $e->detail),
            /* translators: %s: the transport error */
            default       => sprintf(__('DigiKey not reachable: %s', 'taxapidigikey'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('Sign in at developer.digikey.com with the DigiKey account and create an organization and a production app with the API «Product Information V4».', 'taxapidigikey') . '</li><li>'
            . esc_html__('Enter its client ID and client secret under «API» and try the test search.', 'taxapidigikey') . '</li></ol><p>'
            . esc_html__('The purchasing page of Taxmod Stock then shows DigiKey offers per position, priced in euro for Germany. A search is kept for an hour.', 'taxapidigikey') . '</p>';
    }

    /** The connection's keys, sealed in the modeller's vault (D-951), a constant in wp-config.php first (D-944). */
    public static function keys(): StoredSecrets
    {
        return new StoredSecrets(
            new StoredSecret('taxmod_digikey_client_id', 'digikey', 'TAXDIGIKEY_CLIENT_ID'),
            new StoredSecret('taxmod_digikey_client_secret', 'digikey', 'TAXDIGIKEY_CLIENT_SECRET'),
        );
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
