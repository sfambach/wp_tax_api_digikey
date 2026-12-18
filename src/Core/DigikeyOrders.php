<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

use DateTimeImmutable;
use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Import\OrderProposal;
use Taxmod\Core\Import\ProposalKind;
use Taxmod\Core\Import\ProposalLine;

/**
 * DigiKey's Order Status API v4 read into proposals of the modeller's inbox (D-952, D-965: the API brings the orders, the
 * mail only the status). DigiKey splits one web order into sales orders; packing slips, bag labels and myDigiKey name the
 * sales order, and so did the orders taken in from CSV before (e.g. «DigiKey SO 91197519»). So every sales order is one
 * proposal, its number the sales order id; the web order number goes along as evidence.
 *
 * ```mermaid
 * flowchart LR
 *   S["GET orderstatus/v4/orders (date range, 25 a page)"] --> O["Order · SalesOrders · LineItems · ItemShipments"]
 *   R["GET orderstatus/v4/salesorder/{id}"] --> O
 *   O --> P["one proposal per sales order: lines, total, tracking, status"]
 * ```
 *
 * @see https://developer.digikey.com/products/order-status/orderstatus
 */
final class DigikeyOrders
{
    public const PLATFORM    = 'DigiKey';
    public const SOURCE      = 'digikey';
    public const SEARCH      = '/orderstatus/v4/orders';
    public const SALES_ORDER = '/orderstatus/v4/salesorder/';
    /** The most DigiKey gives in one page. */
    public const PAGE_SIZE = 25;
    /** The first run reaches back this far; later runs start at the previous one, less a day. */
    public const DAYS_BACK = 365;

    /** Sales order numbers are digits only (8 today; the web order number has 9 and more). */
    public static function isNumber(string $text): bool
    {
        return preg_match('/^\d{6,12}$/', trim($text)) === 1;
    }

    /** @return array<string, string> the query of one page of the order history */
    public static function query(DateTimeImmutable $from, DateTimeImmutable $to, int $page): array
    {
        return [
            'StartDate'  => $from->format('Y-m-d'),
            'EndDate'    => $to->format('Y-m-d'),
            'PageNumber' => (string) max(1, $page),
            'PageSize'   => (string) self::PAGE_SIZE,
        ];
    }

    /**
     * The orders of one page and how many there are in all.
     *
     * @param array<string, mixed> $answer
     * @return array{total: int, orders: list<array<string, mixed>>}
     */
    public static function page(array $answer): array
    {
        if (! isset($answer['Orders']) && ($error = DigikeySearch::errorText($answer)) !== null) {
            throw DigikeyApiError::refused($error);
        }

        return ['total' => (int) ($answer['TotalOrders'] ?? 0), 'orders' => array_values(array_filter((array) ($answer['Orders'] ?? []), 'is_array'))];
    }

    /**
     * Every sales order of an order as a proposal.
     *
     * @param array<string, mixed> $order one entry of `Orders`
     * @return list<IncomingProposal>
     */
    public static function proposals(array $order): array
    {
        $out = [];

        foreach ((array) ($order['SalesOrders'] ?? []) as $sales) {
            if (is_array($sales) && ($proposal = self::proposal($sales, $order)) !== null) {
                $out[] = $proposal;
            }
        }

        return $out;
    }

    /**
     * One sales order as a proposal; null without a number.
     *
     * @param array<string, mixed> $sales the answer of RetrieveSalesOrder, or one entry of `SalesOrders`
     * @param array<string, mixed> $order the order around it, where known (its number and currency)
     */
    public static function proposal(array $sales, array $order = []): ?IncomingProposal
    {
        if (! isset($sales['SalesOrderId']) && ($error = DigikeySearch::errorText($sales)) !== null) {
            throw DigikeyApiError::refused($error);
        }

        $number = trim((string) ($sales['SalesOrderId'] ?? ''));

        if ($number === '' || $number === '0') {
            return null;
        }

        $lines    = [];
        $tracking = [];
        $shipped  = [];
        $expected = [];

        foreach ((array) ($sales['LineItems'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = (int) ($item['QuantityOrdered'] ?? 0) ?: (int) ($item['QuantityInitialRequested'] ?? 0);
            $maker    = trim((string) ($item['ManufacturerProductNumber'] ?? ''));
            $title    = trim((string) ($item['Description'] ?? ''));
            $lines[]  = new ProposalLine(
                trim($maker . ($maker !== '' && $title !== '' ? ' · ' : '') . $title) ?: trim((string) ($item['DigiKeyProductNumber'] ?? '')),
                $quantity > 0 ? (float) $quantity : null,
                self::money($item['UnitPrice'] ?? null, 5),
                trim((string) ($item['DigiKeyProductNumber'] ?? '')) ?: null,
            );

            foreach ((array) ($item['ItemShipments'] ?? []) as $shipment) {
                if (! is_array($shipment)) {
                    continue;
                }

                if (($parcel = trim((string) ($shipment['TrackingNumber'] ?? ''))) !== '') {
                    $tracking[$parcel] = true;
                }

                if (($day = self::day($shipment['ShippedDate'] ?? null)) !== null) {
                    $shipped[] = $day;
                }

                if (($day = self::day($shipment['ExpectedDeliveryDate'] ?? null)) !== null) {
                    $expected[] = $day;
                }
            }
        }

        $status = (string) ($sales['Status']['SalesOrderStatus'] ?? '');
        sort($shipped);
        rsort($expected);

        return new IncomingProposal(new OrderProposal(
            self::PLATFORM,
            $number,
            self::kind($status),
            self::day($sales['DateEntered'] ?? $order['DateEntered'] ?? null),
            trim((string) ($sales['Currency'] ?? $order['Currency'] ?? '')) ?: 'EUR',
            $lines,
            null,
            self::money($sales['TotalPrice'] ?? null, 2),
            counterparty: self::PLATFORM,
            shippedDate: $shipped[0] ?? null,
            trackingNumbers: array_map('strval', array_keys($tracking)),
            source: self::SOURCE,
            externalId: $number,
            expectedDelivery: $expected[0] ?? null,
            shipper: trim((string) ($sales['ShipMethod'] ?? '')) ?: null,
        ), [
            'web_order'  => trim((string) ($sales['OrderNumber'] ?? $order['OrderNumber'] ?? '')),
            'status'     => trim((string) ($sales['Status']['ShortDescription'] ?? $status)),
            'po'         => trim((string) ($sales['PurchaseOrder'] ?? $order['PONumber'] ?? '')),
        ]);
    }

    /** DigiKey's status of a sales order as the inbox's kind; everything still in the works is «ordered». */
    public static function kind(string $status): ProposalKind
    {
        return match ($status) {
            'Shipped'   => ProposalKind::Shipped,
            'Delivered' => ProposalKind::Delivered,
            'Canceled'  => ProposalKind::Cancelled,
            default     => ProposalKind::Ordered,
        };
    }

    private static function day(mixed $value): ?string
    {
        $text = trim((string) $value);

        if ($text === '' || str_starts_with($text, '0001-')) {
            return null;
        }

        try {
            return (new DateTimeImmutable($text))->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }

    /** A decimal string, never a float (money keeps its digits). */
    private static function money(mixed $amount, int $decimals): ?string
    {
        if (! is_numeric($amount)) {
            return null;
        }

        $text = rtrim(rtrim(number_format((float) $amount, $decimals, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
