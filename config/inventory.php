<?php

return [
    // Use a separate secret for product key fingerprints //
    'hmac_secret' => env('PRODUCT_KEY_HMAC_SECRET', ''),
];
