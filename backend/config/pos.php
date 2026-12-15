<?php

return [
    'super_admin_email' => strtolower(env('POS_SUPER_ADMIN_EMAIL', 'superadmin@iqnetsport.id')),
    'legacy_admin_email' => strtolower(env('POS_LEGACY_ADMIN_EMAIL', 'naufalzakiammar@gmail.com')),
    'super_admin_name' => env('POS_SUPER_ADMIN_NAME', 'IQNETSPORT Super Admin'),
    'super_admin_password' => env('POS_SUPER_ADMIN_PASSWORD'),
];
