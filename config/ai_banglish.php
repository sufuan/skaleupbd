<?php

/**
 * Editable Banglish, Bangla, currency, and common F-commerce typo normalization
 * dictionary used by MessageNormalizer and HybridRetriever.
 * Kept in config so sellers/operators can maintain variants without touching code.
 */
return [
    'bengali_digits' => [
        '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
        '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
    ],

    'currency_tokens' => [
        '৳' => ' taka ',
        'টাকা' => 'taka',
        'টাকায়' => 'taka',
        'টাকায়' => 'taka',
        'tk' => 'taka',
        'taka' => 'taka',
        'bdt' => 'taka',
    ],

    // Exact whole-token replacements (lowercase) for common typos & Banglish variants.
    'token_aliases' => [
        // Price
        'pris' => 'price',
        'prise' => 'price',
        'priz' => 'price',
        'prce' => 'price',
        'dam' => 'price',
        'daam' => 'price',
        'damta' => 'price',
        'mulyo' => 'price',
        'মূল্য' => 'price',
        'দাম' => 'price',
        'দামটা' => 'price',
        'কত' => 'koto',
        'koto' => 'koto',
        'rate' => 'price',

        // Delivery
        'delevery' => 'delivery',
        'delivary' => 'delivery',
        'delivry' => 'delivery',
        'dlvry' => 'delivery',
        'ডেলিভারি' => 'delivery',
        'ডেলিভারী' => 'delivery',
        'চার্জ' => 'charge',
        'charg' => 'charge',
        'chrg' => 'charge',
        'dhk' => 'dhaka',
        'ঢাকা' => 'dhaka',
        'ঢাকার' => 'dhaka',
        'চট্টগ্রাম' => 'chittagong',
        'ctg' => 'chittagong',
        'sylhet' => 'sylhet',
        'সিলেট' => 'sylhet',

        // Stock & availability
        'stoc' => 'stock',
        'stok' => 'stock',
        'স্টক' => 'stock',
        'ase' => 'ache',
        'ache' => 'ache',
        'ase?' => 'ache',
        'আছে' => 'ache',
        'আছেন' => 'achen',
        'nai' => 'nai',
        'নাই' => 'nai',
        'নেই' => 'nai',

        // Products & variants
        'panjabi' => 'panjabi',
        'punjabi' => 'panjabi',
        'panaji' => 'panjabi',
        'পাঞ্জাবি' => 'panjabi',
        'পাঞ্জাবী' => 'panjabi',
        'saree' => 'saree',
        'shari' => 'saree',
        'sharee' => 'saree',
        'শাড়ি' => 'saree',
        'শাড়ি' => 'saree',
        'শাড়ী' => 'saree',
        'tshirt' => 't-shirt',
        'tshrt' => 't-shirt',
        'sada' => 'white',
        'সাদা' => 'white',
        'kalo' => 'black',
        'কালো' => 'black',
        'nil' => 'blue',
        'নীল' => 'blue',
        'lal' => 'red',
        'লাল' => 'red',
        'sobuj' => 'green',
        'সবুজ' => 'green',
        'rong' => 'color',
        'রং' => 'color',
        'কালার' => 'color',
        'সাইজ' => 'size',
        'siz' => 'size',
        'saiz' => 'size',

        // Payment & order
        'bkash' => 'bkash',
        'বিকাশ' => 'bkash',
        'nagad' => 'nagad',
        'নগদ' => 'nagad',
        'cod' => 'cod',
        'advnc' => 'advance',
        'অগ্রিম' => 'advance',
        'ordr' => 'order',
        'অর্ডার' => 'order',
        'cnfrm' => 'confirm',
        'কনফার্ম' => 'confirm',
        'cncl' => 'cancel',
        'ক্যান্সেল' => 'cancel',
        'বাতিল' => 'cancel',
        'রিটার্ন' => 'return',
        'রিফান্ড' => 'refund',
        'ফেরত' => 'return',
        'pls' => 'please',
        'plz' => 'please',
        'vai' => 'vaiya',
        'vaiya' => 'vaiya',
        'ভাই' => 'vaiya',
        'ভাইয়া' => 'vaiya',
        'apu' => 'apu',
        'আপু' => 'apu',
    ],

    // Common Bangla suffixes stripped during lexical search tokenization.
    'bangla_suffixes' => [
        'গুলো', 'গুলা', 'টার', 'টির', 'টা', 'টি', 'এর', 'দের', 'তে',
    ],

    // Keywords indicating a payment proof screenshot (bKash / Nagad / Rocket / bank transfer).
    'payment_proof_keywords' => [
        'bkash', 'nagad', 'rocket', 'trxid', 'trx id', 'transaction id',
        'send money', 'cash out', 'payment successful', 'পেমেন্ট সফল', 'সেন্ড মানি', 'ট্রানজেকশন',
    ],
];
