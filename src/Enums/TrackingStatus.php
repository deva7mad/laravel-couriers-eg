<?php

namespace Deva7mad\LaravelCouriersEg\Enums;

/**
 * Where a parcel is, in our words. Every carrier adapter maps its own codes onto these through an
 * explicit table (ShippingProvider::statusMap), so your app only ever reasons about these.
 *
 *   happy path:  created ─▶ picked_up ─▶ in_transit ─▶ out_for_delivery ─▶ delivered
 *   on the way:  delivery_failed · on_hold          (still with the courier)
 *   for a person: returning · returned · damaged · cancelled · lost · unknown   (flagged, never move the order)
 *
 * Suggested use: apply updates forward only. Once a parcel is at a terminal state nothing changes it,
 * and a happy-path update older than where the parcel already is (a replayed "in transit") is ignored.
 */
enum TrackingStatus: string
{
    case Created = 'created';
    case PickedUp = 'picked_up';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case DeliveryFailed = 'delivery_failed';
    case OnHold = 'on_hold';
    case Delivered = 'delivered';
    case Returning = 'returning';
    case Returned = 'returned';
    case Damaged = 'damaged';
    case Cancelled = 'cancelled';
    case Lost = 'lost';
    /** a code the mapping doesn't list: kept raw on the shipment, flagged, never guessed at */
    case Unknown = 'unknown';

    public function label(): string
    {
        return __("couriers-eg::couriers.tracking.{$this->value}");
    }

    /** An admin should look: a failed attempt, a hold, the parcel going back, broken, called off, gone, or a code we don't map. */
    public function needsAttention(): bool
    {
        return ! in_array($this, [self::Created, self::PickedUp, self::InTransit, self::OutForDelivery, self::Delivered], true);
    }

    /**
     * What the shopper may see under "Shipped": the courier's own progress only. A parcel coming back,
     * broken, lost or on an unmapped code is for support to explain, so it shows nothing extra.
     */
    public function isShownToShopper(): bool
    {
        return in_array($this, [self::PickedUp, self::InTransit, self::OutForDelivery, self::DeliveryFailed, self::OnHold], true);
    }

    /** Nothing after this changes the shipment. */
    public function isTerminal(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Cancelled, self::Lost], true);
    }

    /** Position on the happy path, null off it: only happy-path updates are compared for staleness. */
    public function rank(): ?int
    {
        return match ($this) {
            self::Created => 0,
            self::PickedUp => 1,
            self::InTransit => 2,
            self::OutForDelivery => 3,
            self::Delivered => 4,
            default => null,
        };
    }
}
