<?php

// Overrides only; everything else comes from the package defaults (apexseo/laravel-connector).
return [
    'role_resolver' => App\Support\ApexSeoRoleResolver::class,
    // The ApexSEO desktop app mints login tokens; expire them so a lost laptop cannot publish forever.
    'token_ttl_days' => 90,
];
