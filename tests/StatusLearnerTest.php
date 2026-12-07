<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Carriers\BostaProvider;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Events\UnknownStatusSeen;
use Deva7mad\LaravelCouriersEg\Learning\StatusLearner;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/** Codes nobody mapped are remembered with a suggestion; your overrides win; nothing is applied by itself. */
class StatusLearnerTest extends TestCase
{
    public function test_an_unknown_code_is_remembered_counted_and_announced_once(): void
    {
        Event::fake([UnknownStatusSeen::class]);

        $first = BostaProvider::mapStatus('99', 'Out for delivery with hub courier');
        BostaProvider::mapStatus('99');

        $this->assertSame(TrackingStatus::Unknown, $first);
        $row = app(StatusLearner::class)->unknown('bosta')[0];
        $this->assertSame(['99', 2, 'Out for delivery with hub courier', 'out_for_delivery'], [$row['code'], $row['count'], $row['note'], $row['suggestion']]);
        Event::assertDispatchedTimes(UnknownStatusSeen::class, 1);
    }

    public function test_your_override_wins_over_the_table_and_over_unknown(): void
    {
        config(['couriers-eg.status_overrides.bosta' => ['99' => 'in_transit', '45' => 'on_hold']]);

        $this->assertSame([TrackingStatus::InTransit, TrackingStatus::OnHold], [BostaProvider::mapStatus('99'), BostaProvider::mapStatus('45')]);
        $this->assertSame([], app(StatusLearner::class)->unknown());
    }

    public function test_a_known_code_is_not_remembered_and_learning_can_be_off(): void
    {
        BostaProvider::mapStatus('45');
        config(['couriers-eg.learn_statuses' => false]);
        BostaProvider::mapStatus('98');

        $this->assertSame([], app(StatusLearner::class)->unknown());
    }

    #[DataProvider('words')]
    public function test_suggestions_read_the_carriers_words_in_either_language(string $words, ?TrackingStatus $expected): void
    {
        $this->assertSame($expected, StatusLearner::suggest($words));
    }

    /** @return array<string, array{string, ?TrackingStatus}> */
    public static function words(): array
    {
        return [
            'delivered' => ['DELIVERED_TO_CUSTOMER', TrackingStatus::Delivered],
            'out for delivery' => ['Out For Delivery', TrackingStatus::OutForDelivery],
            'returned to shipper' => ['Returned to shipper', TrackingStatus::Returned],
            'rto' => ['RTO_IN_PROGRESS', TrackingStatus::Returning],
            'failed attempt' => ['Delivery attempt failed', TrackingStatus::DeliveryFailed],
            'arabic delivered' => ['تم التسليم للعميل', TrackingStatus::Delivered],
            'arabic returning' => ['مرتجع', TrackingStatus::Returning],
            'arabic in transit' => ['في الطريق', TrackingStatus::InTransit],
            'nothing to read' => ['ZX-17', null],
        ];
    }

    public function test_the_command_lists_them_with_the_lines_to_paste_and_forgets(): void
    {
        BostaProvider::mapStatus('99', 'Received at sorting hub');

        $this->artisan('couriers:statuses')
            ->expectsOutputToContain("'99' => 'in_transit',")
            ->assertSuccessful();
        $this->artisan('couriers:statuses', ['--forget' => true])->assertSuccessful();
        $this->assertSame([], app(StatusLearner::class)->unknown());
    }
}
