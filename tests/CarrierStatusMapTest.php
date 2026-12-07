<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each carrier's codes onto ours (the explicit tables in Deva7mad\LaravelCouriersEg\Carriers), what our statuses mean
 * for an order, and the shipment's forward-only rule. No database: these depend only on the code.
 */
class CarrierStatusMapTest extends TestCase
{
    /** @return array<string, array{Carrier, string, TrackingStatus}> a carrier code and what it must map to */
    public static function documentedCodes(): array
    {
        return [
            'bosta pickup requested' => [Carrier::Bosta, '10', TrackingStatus::Created],
            'bosta picked up from business' => [Carrier::Bosta, '21', TrackingStatus::PickedUp],
            'bosta between hubs' => [Carrier::Bosta, '30', TrackingStatus::InTransit],
            'bosta out for delivery' => [Carrier::Bosta, '41', TrackingStatus::OutForDelivery],
            'bosta delivered' => [Carrier::Bosta, '45', TrackingStatus::Delivered],
            'bosta returned to business' => [Carrier::Bosta, '46', TrackingStatus::Returned],
            'bosta exception' => [Carrier::Bosta, '47', TrackingStatus::DeliveryFailed],
            'bosta terminated' => [Carrier::Bosta, '48', TrackingStatus::Cancelled],
            'bosta lost' => [Carrier::Bosta, '100', TrackingStatus::Lost],
            'bosta damaged' => [Carrier::Bosta, '101', TrackingStatus::Damaged],
            'bosta on hold' => [Carrier::Bosta, '105', TrackingStatus::OnHold],
            'jnt collected' => [Carrier::Jnt, '1', TrackingStatus::PickedUp],
            'jnt delivery scan' => [Carrier::Jnt, '8', TrackingStatus::OutForDelivery],
            'jnt signed for' => [Carrier::Jnt, '10', TrackingStatus::Delivered],
            'jnt problem scan' => [Carrier::Jnt, '11', TrackingStatus::DeliveryFailed],
            'jnt return scan' => [Carrier::Jnt, '14', TrackingStatus::Returning],
            'jnt return signature' => [Carrier::Jnt, '13', TrackingStatus::Returned],
            'shipblu created' => [Carrier::ShipBlu, 'CREATED', TrackingStatus::Created],
            'shipblu picked up' => [Carrier::ShipBlu, 'PICKED_UP', TrackingStatus::PickedUp],
            'shipblu en route' => [Carrier::ShipBlu, 'EN_ROUTE', TrackingStatus::InTransit],
            'shipblu out for delivery' => [Carrier::ShipBlu, 'OUT_FOR_DELIVERY', TrackingStatus::OutForDelivery],
            'shipblu delivery attempted' => [Carrier::ShipBlu, 'DELIVERY_ATTEMPTED', TrackingStatus::DeliveryFailed],
            'shipblu delivered' => [Carrier::ShipBlu, 'DELIVERED', TrackingStatus::Delivered],
            'shipblu return to origin' => [Carrier::ShipBlu, 'RETURN_TO_ORIGIN', TrackingStatus::Returning],
            'shipblu returned' => [Carrier::ShipBlu, 'RETURNED', TrackingStatus::Returned],
            'shipblu cancelled' => [Carrier::ShipBlu, 'CANCELLED', TrackingStatus::Cancelled],
            'sideup booked without a courier' => [Carrier::SideUp, 'to_be_assigned', TrackingStatus::Created],
            'sideup waiting for pickup' => [Carrier::SideUp, 'to_be_picked', TrackingStatus::Created],
            'sideup with the courier' => [Carrier::SideUp, 'to_be_delivered', TrackingStatus::InTransit],
            'sideup delivered' => [Carrier::SideUp, 'delivered', TrackingStatus::Delivered],
            'sideup returned' => [Carrier::SideUp, 'returned', TrackingStatus::Returned],
            'sideup cancelled' => [Carrier::SideUp, 'cancelled', TrackingStatus::Cancelled],
            'sideup needs action' => [Carrier::SideUp, 'needs_action', TrackingStatus::OnHold],
        ];
    }

    #[DataProvider('documentedCodes')]
    public function test_a_documented_carrier_code_maps_to_its_status(Carrier $carrier, string $code, TrackingStatus $expected): void
    {
        $this->assertSame($expected, CarrierManager::adapter($carrier)::mapStatus($code));
    }

    /** @return array<string, array{Carrier, string}> codes no table lists, including carriers whose docs publish none */
    public static function unlistedCodes(): array
    {
        return [
            'bosta unlisted' => [Carrier::Bosta, '999'],
            'jnt text instead of a number' => [Carrier::Jnt, 'Delivery scan'],
            'shipblu lower case' => [Carrier::ShipBlu, 'delivered'],
            'mylerz (no published list)' => [Carrier::Mylerz, '5'],
            'turbo (no published docs)' => [Carrier::Turbo, '7'],
            'aramex (no published list)' => [Carrier::Aramex, 'SH005'],
        ];
    }

    #[DataProvider('unlistedCodes')]
    public function test_a_code_the_carrier_table_does_not_list_maps_to_unknown(Carrier $carrier, string $code): void
    {
        $this->assertSame(TrackingStatus::Unknown, CarrierManager::adapter($carrier)::mapStatus($code));
    }
}
