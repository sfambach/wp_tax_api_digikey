# src/Core

DigiKey's APIs read and written as plain data, **no WordPress call**, plain PHP 8.2 (the modeller's core types only):

- `DigikeySearch` — keyword search request and answer → offers (the price breaks go out raw, Taxmod Stock picks).
- `DigikeyOAuth` — the 3-legged grant: authorize address, code and refresh forms, token answer → tokens with their ends.
- `DigikeyOrders` — Order Status v4: history query and pages, one inbox proposal per sales order.
- `DigikeyLists` — MyLists v1: a private list and the draft's rows as its parts (the cart).
- `DigikeyLabelReader` — the 2D bag label for the scan engine (`1P`, `30P`, `Q`, `1K`); `DigikeyBarcode` — the legacy 1D code
  and DigiKey's answer for it.
- `DigikeyApiError` — why a call gave nothing (reason + detail; the boundary words it).
