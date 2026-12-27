<?php

/*
| How long data of outside services may be kept. The limits come from their terms and are explained in
| docs/data-retention.md. A Super Admin can only choose a shorter time, or a longer one with the written consent of the
| service on record. "preview" counts expired data and removes nothing; live collection stays off until it is "delete".
*/
return [
    'default_mode' => 'preview',

    // Hours. "early" is how long before the limit data is removed, so a late schedule does not break the limit.
    'upwork' => ['limit' => 24, 'early' => 2],
    'semrush' => ['limit' => 30 * 24, 'early' => 12, 'limit_with_consent' => 730 * 24],

    // Collection stops when expired data was not removed for this many hours.
    'overdue_after' => 6,
];
