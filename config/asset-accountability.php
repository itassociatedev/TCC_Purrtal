<?php

return [
    /*
     * Rows created by the accountability backfill (people who already held an asset before the
     * history table existed). true: they count as "pending acknowledgment" like any new
     * assignment, so every current holder sees a reminder until they acknowledge or IT marks the
     * paper form. false: they are not counted as pending.
     * Open question for the lead dev; the build plan's default is true.
     */
    'backfill_requires_acknowledgment' => (bool) env('ASSET_BACKFILL_REQUIRES_ACKNOWLEDGMENT', true),

    /* Issue types an employee can pick when reporting a problem with an asset. */
    'issue_types' => ['damaged', 'needs_repair', 'lost', 'stolen', 'other'],
];
