<?php
/**
 * Copy to movies/config.php on the server (Plesk → Files). Never commit config.php.
 * Leave narration_token empty until you want an assistant to post booth lines.
 * Do not put stream keys in this file.
 */
return [
    // Extra AllTheRex emails that may open the shelf desk, besides display name MasterGus.
    'owner_emails' => [
        // 'you@example.com',
    ],

    // Optional. 16 or more random characters. Sent as: Authorization: Bearer <token>
    // Used for booth lines and catalog writes. Leave blank to allow only a signed-in owner.
    'narration_token' => '',
];
