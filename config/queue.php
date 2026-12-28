<?php

// Nothing is queued today; "sync" avoids depending on a worker.
return [
    'default' => 'sync',
    'connections' => ['sync' => ['driver' => 'sync']],
    'batching' => ['database' => 'pgsql', 'table' => 'job_batches'],
    'failed' => ['driver' => 'null'],
];
