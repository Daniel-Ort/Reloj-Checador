<?php

return [
    'credentials' => json_decode((string) env('TENANT_DATABASE_CREDENTIALS', '{}'), true) ?: [],
];