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

    /*
     * Employee / paper acknowledgment of assigned assets is retired (Nico, 2026-12-15): employees only
     * see their personal and shared assets, and the IT Supervisor bulk-approves everyone else's asset
     * changes in Asset Approvals. Set true to bring the old per-holder acknowledgment flow back.
     */
    'acknowledgment_enabled' => (bool) env('ASSET_ACKNOWLEDGMENT_ENABLED', false),

    /* Signed accountability forms (Jamiero, 2027-01-02). */
    'signed_forms' => [
        // Who signs for a shared asset: 'leader' (each member when there is no team leader) or 'everyone'.
        'shared_signer' => 'leader',
        // true: a scan the IT Supervisor uploads also waits for approval.
        'supervisor_upload_needs_approval' => false,
    ],

    /*
     * Departments whose people move between branches. A shared asset of one of these belongs to the whole
     * department, whatever branch the asset is in. Every other department counts per branch.
     */
    'roving_departments' => ['Information Technology', 'Audit'],

    /* Issue types an employee can pick when reporting a problem with an asset. */
    'issue_types' => ['damaged', 'needs_repair', 'lost', 'stolen', 'other'],
];
