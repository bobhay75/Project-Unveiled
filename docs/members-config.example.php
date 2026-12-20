<?php
// Outside public_html, permissions 0600; never commit configured credentials.
return [
    'enabled'=>false, 'mode'=>'sandbox', 'live_approved'=>false,
    'origin'=>'', 'private_dir'=>'',
    'client_id'=>'', 'client_secret'=>'', 'rate_secret'=>'',
    'plans'=>['reader'=>'','supporter'=>'','patron'=>''],
    'ai_key'=>'', 'ai_model'=>'gpt-4.1-mini', 'daily_ai_limit'=>20,
];
