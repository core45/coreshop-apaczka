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
        'outcome_unknown' => 'Apaczka did not answer the order of shipment :shipment, so the order may exist. Nothing is sent again: check the Apaczka panel, then resolve the shipment on the Apaczka shipments page ("Adopt Apaczka order" or "Confirmed not sent"), or with apaczka:resolve-send :shipment and --order-id or --not-sent.',
        'not_unknown' => 'This shipment is not waiting for a decision about an unanswered Apaczka order.',
        'invalid_order_id' => 'An Apaczka order id is a number.',
        'reference_mismatch' => 'Apaczka order :id does not carry this shipment\'s reference, so it is not this shipment\'s order.',
        'adopt_cancelled' => 'Apaczka order :id is cancelled.',
        'confirmed_not_sent' => 'Apaczka did not create this order (confirmed by the owner). It can be sent again.',
        'order_known' => 'Apaczka created order :id for this shipment, so it is not unsent: adopt it ("Adopt Apaczka order" on the Apaczka shipments page, or apaczka:resolve-send without options).',
    ],
    'resolve' => [
        'one_option' => 'Give only one of --order-id or --not-sent.',
        'missing_option' => 'This shipment recorded no Apaczka order id: give --order-id with the order found in the Apaczka panel, or --not-sent when Apaczka has no order for it.',
        'not_found' => 'No Apaczka shipment with this id.',
        'adopted' => 'Shipment :shipment now has Apaczka order :order.',
        'not_sent' => 'Shipment :shipment is marked as not sent; its line is free again.',
        'unexpected' => 'The shipment could not be resolved; the details are in the log.',
    ],
    'page' => [
        'navigation_label' => 'Apaczka shipments',
        'title' => 'Apaczka shipments',
        'subheading' => 'Outbound Apaczka parcels. Select the parcels you hand to the courier to print their handover protocol, or resolve a send that Apaczka never answered.',
        'columns' => [
            'order' => 'Order',
            'reference' => 'Reference',
            'external_id' => 'Apaczka order',
            'tracking_number' => 'Waybill',
            'status' => 'Status',
            'error' => 'Message',
            'created_at' => 'Created',
        ],
    ],
    'handover' => [
        'action' => 'Handover protocol',
        'failed' => 'The handover protocol could not be printed',
        'none' => 'None of the selected shipments has an Apaczka order that can be handed over.',
        'too_many' => 'Select at most :max shipments for one handover protocol.',
        'forbidden' => 'You may not print the handover protocol for one of the selected shipments.',
        'unexpected' => 'Something went wrong; the details are in the log.',
    ],
    'recovery' => [
        'adopt' => 'Adopt Apaczka order',
        'adopt_description' => 'Find the order with reference :reference in the Apaczka panel and enter its id. Nothing is sent to Apaczka.',
        'adopt_recorded' => 'Apaczka answered this shipment\'s send with order :id, so it is filled in.',
        'order_id' => 'Apaczka order id',
        'adopted' => 'The shipment now has Apaczka order :order.',
        'confirm_not_sent' => 'Confirmed not sent',
        'confirm_heading' => 'Apaczka has no order for this shipment?',
        'confirm_unanswered' => 'Apaczka did not answer the send of this shipment (:time), so the order may exist. Search the Apaczka panel for reference :reference first, and if the order is there, use "Adopt Apaczka order" instead. Confirming frees the line: the next Create or Retry sends a new order, and if Apaczka has this one, the parcel is sent twice.',
        'confirm_interrupted' => 'Warning: the send of this shipment started at :time and never finished, because the process stopped during the Apaczka call. Apaczka may well have created the order. Search the Apaczka panel for reference :reference before you confirm, and if the order is there, use "Adopt Apaczka order" instead. Confirming frees the line: the next Create or Retry sends a new order, and if Apaczka has this one, the parcel is sent twice.',
        'not_sent' => 'The shipment is marked as not sent; its line is free again.',
        'failed' => 'The shipment could not be resolved',
        'unexpected' => 'Something went wrong; the details are in the log.',
    ],
];
