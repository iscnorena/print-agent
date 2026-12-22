<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Privacy notice
    |--------------------------------------------------------------------------
    |
    | Who answers for the customers' personal data (LFPDPPP) on the public
    | /privacidad and /eliminar-datos pages, which Meta also links to.
    |
    */

    'owner' => env('PRIVACY_OWNER', 'Papelería Gabbana'),

    'email' => env('PRIVACY_EMAIL', 'gabbanacopala@gmail.com'),

    // Optional street address; the pages leave it out while it is empty.
    'address' => env('PRIVACY_ADDRESS'),

    'updated_at' => '22 de diciembre de 2026',

];
