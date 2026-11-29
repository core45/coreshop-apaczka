<?php

declare(strict_types=1);

return [
    'navigation_label' => 'Apaczka settings',
    'title' => 'Apaczka settings',
    'subheading' => 'How this shop sends parcels through Apaczka. Only values that differ from the default are stored: a field left empty, or set to its default value, follows the default. The app id and secret stay in .env and are not shown here.',
    'save' => 'Save settings',
    'saved' => 'Apaczka settings saved',

    'sections' => [
        'connection' => 'Connection',
        'sender' => 'Sender',
        'sending' => 'Sending and parcel',
        'cod' => 'Cash on delivery',
    ],

    'fields' => [
        'credentials' => 'API credentials',
        'environment' => 'Environment',
        'sender_name' => 'Company or sender name',
        'sender_contact_person' => 'Contact person',
        'sender_street' => 'Street and number',
        'sender_postal_code' => 'Postcode',
        'sender_city' => 'City',
        'sender_country_code' => 'Country code',
        'sender_phone' => 'Phone',
        'sender_email' => 'Email',
        'pickup_type' => 'Default pickup',
        'label_format' => 'Label format',
        'parcel_length_mm' => 'Default parcel length (mm)',
        'parcel_width_mm' => 'Default parcel width (mm)',
        'parcel_height_mm' => 'Default parcel height (mm)',
        'parcel_weight_g' => 'Default parcel weight (g)',
        'cod_bankaccount_id' => 'Apaczka bank account id',
        'cod_bankaccount' => 'Bank account number',
        'cod_max' => 'Highest cash on delivery amount: :service',
    ],

    'help' => [
        'credentials' => 'Set APACZKA_APP_ID and APACZKA_APP_SECRET in .env.',
        'sender' => 'The address parcels are collected from. Every field except the contact person is required before a shipment can be created.',
        'pickup_type' => 'Drop-off means you take the parcel to the carrier; courier means the carrier collects it.',
        'cod' => 'The bank account that receives the cash on delivery payments. The Apaczka account id is preferred over a raw number.',
        'cod_bankaccount_id' => 'The id of a bank account saved in your Apaczka panel. When set, the account number below is ignored.',
        'cod_bankaccount' => 'Used only when no Apaczka account id is set.',
    ],

    'validation' => [
        'cod_bankaccount' => 'This is not a valid account number: enter the 26-digit Polish account number (NRB) or an IBAN, and check it for typos.',
    ],

    'hint' => [
        'default' => 'Default',
        'stored' => 'Set on this page',
    ],

    'credentials' => [
        'set' => 'Set',
        'not_set' => 'Not set',
    ],

    'environment' => [
        'sandbox' => 'Sandbox (test)',
        'production' => 'Production',
    ],

    'pickup_types' => [
        'self' => 'Drop-off by the sender',
        'courier' => 'Courier pickup',
    ],

    'rows' => [
        'navigation_label' => 'Apaczka markup',
        'title' => 'Apaczka markup per shipping method',
        'subheading' => 'The customer pays the live Apaczka price plus the percentage, plus the fixed amount once per shipment. Zero and zero leave the Apaczka price unchanged.',
        'edit' => 'Edit markup',
        'saved' => 'Markup saved',
        'columns' => [
            'name' => 'Shipping method',
            'handler' => 'Handler',
            'markup_fixed' => 'Fixed markup',
            'markup_percent' => 'Percent markup',
        ],
        'fields' => [
            'markup_fixed' => 'Fixed markup',
            'markup_percent' => 'Percent markup',
        ],
        'help' => [
            'markup_fixed' => 'In the shop main currency, for example 4,50.',
            'markup_percent' => 'From 0 to 999,99.',
        ],
        'validation' => [
            'markup_fixed' => 'Enter a non-negative amount with at most two decimals, for example 1 234,50.',
            'markup_fixed_max' => 'The amount is too high.',
            'markup_percent' => 'Enter a percentage from 0 to 999,99.',
        ],
    ],
];
