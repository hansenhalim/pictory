<?php

/*
 * The business details printed on every quotation and invoice.
 */
return [

    'payment' => [
        'account_name' => env('INVOICE_ACCOUNT_NAME', 'Niko Indrawan'),
        'account_number' => env('INVOICE_ACCOUNT_NUMBER', '0201 31 2727'),
        'bank' => env('INVOICE_BANK', 'Bank Central Asia'),
    ],

    'contact' => [
        'instagram' => env('INVOICE_INSTAGRAM', '@pictory.photo'),
        'whatsapp' => env('INVOICE_WHATSAPP', '+62 815 888 1714'),
        'website' => env('INVOICE_WEBSITE', 'pictory.id'),
    ],

];
