<?php

declare(strict_types=1);

return [
    'content' => 'Order :reference',
    'templates' => [
        'products' => 'From the order products',
        'default' => 'Default parcel (settings)',
    ],
    'sending_methods' => [
        'self' => 'Drop off at a point or branch',
        'courier' => 'Courier pickup on :date, :from–:to',
    ],
    'errors' => [
        'receiver_incomplete' => 'The delivery address is incomplete: Apaczka needs the receiver name, street, postal code, city and country. Complete the order address and try again.',
        'missing_point' => 'This Apaczka service delivers to a pickup point, but the order has none.',
        'sender_incomplete' => 'The sender address on the Apaczka settings page is incomplete.',
        'insurance_currency' => 'Apaczka insures in PLN only, and this order is in another currency.',
        'cod_bank_account' => 'Cash on delivery needs a bank account: enter the COD bank account on the Apaczka settings page.',
        'service_unavailable' => 'Apaczka does not offer this service for this parcel.',
        'outcome_unknown' => 'Apaczka did not answer the order of shipment :shipment, so the order may exist. Nothing is sent again: check the Apaczka panel, then run apaczka:resolve-send :shipment with --order-id or --not-sent.',
        'not_unknown' => 'This shipment is not waiting for a decision about an unanswered Apaczka order.',
        'invalid_order_id' => 'An Apaczka order id is a number.',
        'reference_mismatch' => 'Apaczka order :id does not carry this shipment\'s reference, so it is not this shipment\'s order.',
        'adopt_cancelled' => 'Apaczka order :id is cancelled.',
        'confirmed_not_sent' => 'Apaczka did not create this order (confirmed by the owner). It can be sent again.',
        'order_known' => 'Apaczka created order :id for this shipment, so it is not unsent: adopt it (apaczka:resolve-send without options).',
    ],
    'resolve' => [
        'one_option' => 'Give exactly one of --order-id or --not-sent.',
        'not_found' => 'No Apaczka shipment with this id.',
        'adopted' => 'Shipment :shipment now has Apaczka order :order.',
        'not_sent' => 'Shipment :shipment is marked as not sent; its line is free again.',
        'unexpected' => 'The shipment could not be resolved; the details are in the log.',
    ],
];
