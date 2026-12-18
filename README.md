# Taxmod DigiKey

DigiKey connection for the [Taxonomy Modeller](https://github.com/sfambach/wp-taxonomy-modeler) (WordPress plugin).

**Status (needs modeller 0.2.412: limited HTTP port D-1713, `StoredSecrets`, module tabs D-1741, scan engine D-1789):**

- **Search** (Product Information API v4, on the app's own token — no grant needed): the purchasing page «Einkauf» of
  [Taxmod Stock](https://github.com/sfambach/wp_tax_stock) shows DigiKey offers per position beside those of the other
  suppliers (filter `taxmod_supplier_offers`, D-1027 E6): number, maker and maker number, stock, minimum quantity and the
  price breaks as read (Taxmod Stock picks the break for the quantity bought). Every package (cut tape, reel …) is an offer
  of its own, priced in euro for Germany. A search is kept for an hour.
- **Grant** (3-legged OAuth): «Grant access» in the tab sends the account owner to DigiKey; DigiKey sends the grant back to
  the REST route `taxmod-digikey/v1/oauth` (on fambach.net: `https://www.fambach.net/wp-json/taxmod-digikey/v1/oauth`, the
  callback registered with the app). A one-time `state` (15 minutes, bound to the user who started it) stands in for the
  nonce. Access and refresh token are sealed in the modeller's vault; the access token is renewed shortly before it ends, a
  refused renewal ends the grant and the tab asks to grant again.
- **Orders** (Order Status API v4): a source of the modeller's inbox (`taxmod_import_sources`, duty row «DigiKey»: orders and
  prices from here, status from mail, D-965). Once a day it reads the order history (first run a year back, later runs from
  a month before the previous one) and brings every **sales order** as a proposal — its number the sales order id as on the
  packing slip and bag label, lines with DigiKey number, quantity and unit price, total, status, tracking numbers, shipped and
  expected delivery day. «Fetch this order» brings one sales order by its number.
- **Cart** (MyLists API v1): «Put into the cart at DigiKey» on a purchase draft (`taxmod_supplier_cart`) makes a new private
  list in myLists with the draft's rows (DigiKey number, else the maker's; the material's mark as customer reference). Nothing
  is ordered: the order is placed at DigiKey by hand.
- **Scan** (filter `taxmod_scan_readers`): the DataMatrix on a DigiKey bag is read locally — maker part (`1P`), DigiKey part
  (`30P`), quantity (`Q`) and the sales order (`1K`); the customer reference `P` is no part. The legacy 1D code of older bags is
  read by the Barcoding API v3 (only with the grant; one call per new code, kept a day).
- Every call goes through the modeller's limited HTTP port (D-1713: at most 2 calls a second and 1000 a day for all of
  DigiKey).

Every shop connection is a module of its own (D-1006,
[concept](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md)).

## Setup

1. Activate this module.
2. At developer.digikey.com, give the production app Product Information V4, Order Status, MyLists and Barcode, and enter
   the callback URL the tab shows (`…/wp-json/taxmod-digikey/v1/oauth`).
3. *Logistik › Einstellungen › DigiKey*: enter client ID and secret under «API», save, try the test search.
4. Click «Grant access» and sign in at DigiKey with the ordering account.

## Development

`composer install`, then `vendor/bin/phpunit` (core suite, no WordPress), `php scripts/dev/boundary-check.php` (the boundary
with the modeller's real vault, port and scan engine, WordPress and HTTP replaced by arrays) and
`php scripts/dev/load-order-check.php`.
The fixtures in `tests/Core/fixtures` follow the documented answers and are synthetic.

## License

Copyright (C) 2026 Stefan Fambach (SteFam), https://www.fambach.net — [PolyForm Noncommercial 1.0.0](LICENSE.md).
Commercial use needs the owner's prior consent.

## Authors

- **Stefan Fambach** (SteFam) – idea and concept, review and testing – https://www.fambach.net
- **Claude** (Anthropic AI) – implementation, via Claude Code

## AI disclosure

This project is built with AI assistance. Stefan Fambach had the idea, wrote the concept and reviews and tests every change; the implementation (code and documentation) is written largely by Claude (Anthropic) via Claude Code.
