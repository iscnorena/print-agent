<?php

/*
| WhatsApp Business Cloud API (official Meta API).
|
| The platform has its own Meta app and WhatsApp Business Account; every print
| shop adds its own phone number to it. Incoming messages carry the number's
| phone_number_id, which tells us the business (businesses.whatsapp_phone_number_id).
| A Meta app sends every webhook to a single callback URL, so this app cannot
| share a Meta app with another project.
*/

return [

    'base_url' => env('WHATSAPP_BASE_URL', 'https://graph.facebook.com'),

    'api_version' => env('WHATSAPP_API_VERSION', 'v25.0'),

    /*
    | Permanent token of the Meta system user; it can send from every number of the WABA.
    */
    'token' => env('WHATSAPP_TOKEN'),

    /*
    | App secret: signs every webhook POST (X-Hub-Signature-256). Required in production.
    */
    'app_secret' => env('WHATSAPP_APP_SECRET'),

    /*
    | Any long random string; the same one goes in Meta when configuring the webhook.
    */
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    /*
    | Queue for incoming messages, so the webhook answers Meta right away.
    */
    'queue' => env('WHATSAPP_QUEUE', 'default'),

    /*
    | Largest file a customer may send, in kilobytes (same limit as the web upload).
    */
    'max_media_kb' => (int) env('WHATSAPP_MAX_MEDIA_KB', env('PRINTING_MAX_UPLOAD_KB', 20480)),

    /*
    | Seconds without new files before the bot answers, so several files sent in
    | a row become one order and get one reply.
    */
    'collect_seconds' => (int) env('WHATSAPP_COLLECT_SECONDS', 15),

    /*
    | Unanswered orders, in hours since the customer's last message. WhatsApp only
    | lets the bot write freely for 24 hours after it, so the reminder goes before:
    | answering it reopens the window. Abandoned orders keep their files until purged.
    */
    'remind_after_hours' => (int) env('WHATSAPP_REMIND_AFTER_HOURS', 22),
    'abandon_after_hours' => (int) env('WHATSAPP_ABANDON_AFTER_HOURS', 24),
    'purge_after_hours' => (int) env('WHATSAPP_PURGE_AFTER_HOURS', 72),

];
