<?php

namespace Deva7mad\LaravelCouriersEg\Data;

/** A printable label: the file itself (kept on our private disk), or only a link when that is all the carrier gives. */
final readonly class ShippingLabel
{
    public function __construct(
        public ?string $contents,
        public string $mimeType = 'application/pdf',
        public ?string $url = null,
    ) {}
}
