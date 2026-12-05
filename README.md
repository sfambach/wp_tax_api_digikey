# Taxmod DigiKey

DigiKey connection for the [Taxonomy Modeller](https://github.com/sfambach/wp-taxonomy-modeler) (WordPress plugin).

**Status 0.0.1 (needs modeller 0.2.343: limited HTTP port D-1713 and `StoredSecrets`; Taxmod Stock with `breaks` (Lager #347)):**

- **Search API** (DigiKey Product Information API v4): with a client ID and client secret of a production app at developer.digikey.com (free, «Product Information V4»; 1000 calls a day) — tab «DigiKey», stored encrypted in the modeller's vault, or `TAXDIGIKEY_CLIENT_ID` / `TAXDIGIKEY_CLIENT_SECRET` in
  wp-config.php — the purchasing page «Einkauf» of [Taxmod Stock](https://github.com/sfambach/wp_tax_stock) shows
  DigiKey offers per position beside those of the other suppliers (filter `taxmod_supplier_offers`, D-1027 E6): number,
  maker and maker number, stock, minimum quantity and the price breaks as read (Taxmod Stock picks the break for the quantity bought). Every package (cut tape, reel …) is an offer of its own, priced in euro for Germany. The access token is kept until it runs out.
  A search is kept for an hour; every call goes through the modeller's limited HTTP port (D-1713: at most 2 calls a second and 1000 a day). The tab has a test search.
- **Not yet:** cart and order history.

Every shop connection is a module of its own (D-1006,
[concept](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md)).

## Setup

1. Activate this module.
2. *Taxonomy Modeller → Configuration → DigiKey*: enter the keys under «API» and try the test search.

## Development

`composer install`, then `vendor/bin/phpunit` (core suite, no WordPress) and `php scripts/dev/load-order-check.php`.
The fixtures in `tests/Core/fixtures` follow the documented answers and are synthetic.

## License

Copyright (C) 2026 Stefan Fambach (SteFam), https://www.fambach.net — [PolyForm Noncommercial 1.0.0](LICENSE.md).
Commercial use needs the owner's prior consent.

## Authors

- **Stefan Fambach** (SteFam) – idea and concept, review and testing – https://www.fambach.net
- **Claude** (Anthropic AI) – implementation, via Claude Code

## AI disclosure

This project is built with AI assistance. Stefan Fambach had the idea, wrote the concept and reviews and tests every change; the implementation (code and documentation) is written largely by Claude (Anthropic) via Claude Code.
