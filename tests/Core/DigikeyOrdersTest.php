<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Import\ProposalKind;
use TaxApiDigikey\Core\DigikeyApiError;
use TaxApiDigikey\Core\DigikeyOrders;

/** The fixture follows the v4 schema of DigiKey's Order Status API (synthetic, cut to the fields the module reads). */
final class DigikeyOrdersTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function page(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/orders-page.json'), true);
    }

    public function testTheQueryAsksAFullPageOfTheRange(): void
    {
        self::assertSame(['StartDate' => '2025-12-18', 'EndDate' => '2026-12-18', 'PageNumber' => '2', 'PageSize' => '25'],
            DigikeyOrders::query(new DateTimeImmutable('2025-12-18'), new DateTimeImmutable('2026-12-18 19:00'), 2));
    }

    public function testEverySalesOrderIsOneProposalNumberedBySalesOrderId(): void
    {
        $page      = DigikeyOrders::page(self::page());
        $proposals = DigikeyOrders::proposals($page['orders'][0]);

        self::assertSame(1, $page['total']);
        self::assertCount(2, $proposals);
        $first = $proposals[0]->proposal;
        self::assertSame(['DigiKey', '91234567', ProposalKind::Shipped, '2026-11-28', 'EUR', '23.4', 'digikey', '91234567'],
            [$first->platform, $first->orderNumber, $first->kind, $first->orderDate, $first->currency, $first->total, $first->source, $first->externalId]);
        self::assertSame(['1Z999AA10123456784'], $first->trackingNumbers);
        self::assertSame(['2026-11-29', '2026-12-02', 'UPS Express'], [$first->shippedDate, $first->expectedDelivery, $first->shipper]);
        self::assertSame('942840471', $proposals[0]->evidence['web_order']);
    }

    public function testLinesCarryDigikeyNumberQuantityAndUnitPriceAsText(): void
    {
        $lines = DigikeyOrders::proposals(DigikeyOrders::page(self::page())['orders'][0])[0]->proposal->lines;

        self::assertSame(['BC547CTA · TRANS NPN 45V 0.1A TO92-3', 10.0, '0.19', 'BC547CTACT-ND'], [$lines[0]->title, $lines[0]->quantity, $lines[0]->unitPrice, $lines[0]->articleNumber]);
        self::assertSame(['5', '4.3'], [(string) $lines[1]->quantity, $lines[1]->unitPrice]);
    }

    public function testASalesOrderStillInTheWorksIsOrderedAndTakesTheOrdersCurrency(): void
    {
        $second = DigikeyOrders::proposals(DigikeyOrders::page(self::page())['orders'][0])[1]->proposal;

        self::assertSame([ProposalKind::Ordered, 'EUR', '2026-11-28', []], [$second->kind, $second->currency, $second->orderDate, $second->trackingNumbers]);
    }

    public function testStatusesMapToKinds(): void
    {
        self::assertSame([ProposalKind::Delivered, ProposalKind::Cancelled, ProposalKind::Ordered],
            [DigikeyOrders::kind('Delivered'), DigikeyOrders::kind('Canceled'), DigikeyOrders::kind('Processing')]);
    }

    public function testASingleSalesOrderAnswerReadsTheSameWay(): void
    {
        $sales = self::page()['Orders'][0]['SalesOrders'][0];

        self::assertSame('91234567', DigikeyOrders::proposal($sales)?->proposal->orderNumber);
    }

    public function testARefusalIsAnError(): void
    {
        $this->expectException(DigikeyApiError::class);
        DigikeyOrders::page(['title' => 'Unauthorized', 'status' => 401, 'detail' => 'Bearer token expired']);
    }

    public function testSalesOrderNumbersAreDigits(): void
    {
        self::assertSame([true, true, false, false], [DigikeyOrders::isNumber('91197519'), DigikeyOrders::isNumber(' 942840471 '), DigikeyOrders::isNumber('SO 9119'), DigikeyOrders::isNumber('12345')]);
    }
}
