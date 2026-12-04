<?php

return [
    // Legal entity name printed on invoices, payroll, leave forms, Excel headers and tax XML.
    // Set COMPANY_LEGAL_NAME once in .env per client; nothing else hard-codes it.
    'legal_name' => env('COMPANY_LEGAL_NAME', ''),
    'address' => env('COMPANY_ADDRESS', ''),
];
