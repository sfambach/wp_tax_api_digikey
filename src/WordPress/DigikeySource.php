<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use DateTimeImmutable;
use Taxmod\Core\Import\FetchBatch;
use Taxmod\Core\Import\FetchingSource;
use Taxmod\Core\Import\SearchingSource;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyOrders;

/**
 * DigiKey as a source of the modeller's inbox (D-952): it brings the DigiKey orders itself — the API is the truth, mail
 * only the status (D-965) — with their lines, unit prices, status and tracking numbers, once a day and on the button, and
 * fetches one sales order on request («Fetch this order», D-948). Without the account's grant it brings nothing.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/konzept.md
 */
final class DigikeySource implements FetchingSource, SearchingSource
{
    /** A late shipment or status change of an order entered before the last run is still seen. */
    private const OVERLAP = '-30 days';

    public function key(): string
    {
        return Plugin::TAB;
    }

    public function label(): string
    {
        return __('DigiKey', 'taxapidigikey');
    }

    /** The default only: the modeller lets him choose per module (D-981). */
    public function interval(): int
    {
        return (new Connection())->isConnected() ? DAY_IN_SECONDS : 0;
    }

    public function fetch(?string $cursor): FetchBatch
    {
        $now    = new DateTimeImmutable('now', wp_timezone());
        $oldest = $now->modify('-' . DigikeyOrders::DAYS_BACK . ' days');
        $from   = $oldest;

        if ($cursor !== null) {
            try {
                $from = max($oldest, (new DateTimeImmutable($cursor))->modify(self::OVERLAP));
            } catch (\Exception) {
                $from = $oldest;
            }
        }

        try {
            $proposals = (new DigikeyClient(new Connection()))->orders($from, $now);
        } catch (DigikeyApiError $e) {
            throw new \RuntimeException(Plugin::message($e), 0, $e);
        }

        return new FetchBatch($proposals, $now->format(DATE_ATOM));
    }

    public function search(string $text): FetchBatch
    {
        $number = trim($text);

        if (! DigikeyOrders::isNumber($number)) {
            throw new \InvalidArgumentException(__('A DigiKey sales order number has 6 to 12 digits (packing slip, bag label, myDigiKey).', 'taxapidigikey'));
        }

        try {
            $proposal = (new DigikeyClient(new Connection()))->salesOrder($number);
        } catch (DigikeyApiError $e) {
            throw new \RuntimeException(Plugin::message($e), 0, $e);
        }

        return new FetchBatch($proposal === null ? [] : [$proposal], null);
    }
}
