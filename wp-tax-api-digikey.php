<?php declare(strict_types=1);

/**
 * Plugin Name:       Taxmod DigiKey
 * Description:       DigiKey for the Taxonomy Modeller: searches parts over the DigiKey Product Information API for the purchasing page.
 * Version:           0.0.2
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Stefan Fambach (SteFam), Claude (Anthropic AI)
 * Author URI:        https://www.fambach.net
 * License:           PolyForm Noncommercial 1.0.0
 * License URI:       https://polyformproject.org/licenses/noncommercial/1.0.0/
 * Text Domain:       taxapidigikey
 * GitHub Plugin URI: sfambach/wp_tax_api_digikey
 * Primary Branch:    main
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */

if (! defined('ABSPATH')) {
    exit;
}

$taxapidigikeyAutoloader = __DIR__ . '/vendor/autoload.php';

if (! is_readable($taxapidigikeyAutoloader)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p><strong>Taxmod DigiKey:</strong> '
            . esc_html__('run "composer install" in the plugin folder — the autoloader is missing.', 'taxapidigikey')
            . '</p></div>';
    });

    return;
}

require_once $taxapidigikeyAutoloader;

TaxApiDigikey\WordPress\Plugin::boot();
