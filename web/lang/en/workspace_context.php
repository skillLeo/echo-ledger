<?php

declare(strict_types=1);

/*
 * The Workspace page's words read in their context. A short word in ur.json carries its most general meaning; here the
 * narrower one, whose English is the same word, byte for byte (see lang/en/assist_context.php for the naming).
 */
return [
    // The pending invitations' column: when the invitation was sent.
    'col_sent' => 'Sent',
    // The roles guide's first column ("May … record, upload, import") and the mark under the reader's own role.
    'roles_may' => 'May',
    'roles_you' => 'you',
];
