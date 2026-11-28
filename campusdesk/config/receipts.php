<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Institution identity
    |--------------------------------------------------------------------------
    |
    | Printed at the top of every pickup receipt. The logo is deliberately not
    | configured here yet: the asset is still in production, so V1 ships a
    | text-only header.
    |
    */

    'university_name' => env('RECEIPT_UNIVERSITY_NAME', 'University of Buea'),

    'platform_name' => env('RECEIPT_PLATFORM_NAME', 'CampusDesk'),

    /*
    |--------------------------------------------------------------------------
    | Receipt codes
    |--------------------------------------------------------------------------
    |
    | A receipt stores only its six character code (e.g. "4F7QK2"). The printed
    | label is derived as {prefix}-{issue year}-{code}. The alphabet is Crockford
    | base32 with the ambiguous characters I, L, O and U removed, because these
    | codes are read off paper and typed by hand at a counter.
    |
    */

    'code_prefix' => env('RECEIPT_CODE_PREFIX', 'CD'),

    'code_length' => 6,

    'code_alphabet' => '0123456789ABCDEFGHJKMNPQRSTVWXYZ',

    'code_max_attempts' => 5,

    /*
    |--------------------------------------------------------------------------
    | Dates and paper
    |--------------------------------------------------------------------------
    |
    | Receipts are rendered in local university time regardless of the
    | application timezone, so a document issued just after midnight never
    | shows a date and a year that disagree.
    |
    */

    'timezone' => env('RECEIPT_TIMEZONE', 'Africa/Douala'),

    'date_format' => 'd M Y, H:i',

    'default_format' => 'a5',

    'formats' => ['a5', 'a4', 'a6'],

];
