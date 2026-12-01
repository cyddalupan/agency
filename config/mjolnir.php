<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Privileged ("sees everything") accounts
    |--------------------------------------------------------------------------
    |
    | Client request (2026-09-28): only MAE, EVELYN and ANGEL should see the
    | full picture — every Receivable/Expense record (not just their own),
    | the Backout/Cancelled/Repat folder, the Statistics report, the full
    | Reports tab, and be allowed to create Agent Deductions.
    |
    | Everyone else is scoped to "own records only" and loses the gated items.
    |
    | Matched case-insensitively against User::name (trimmed) and the local
    | part of User::email. Overridable via env MJOLNIR_PRIVILEGED_ACCOUNTS
    | (comma-separated), e.g. "MAE,EVELYN,ANGEL".
    */
    'privileged_accounts' => array_values(array_filter(array_map(
        fn ($v) => strtoupper(trim($v)),
        explode(',', (string) env('MJOLNIR_PRIVILEGED_ACCOUNTS', 'MAE,EVELYN,ANGEL'))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Branch user restrictions (TEMPORARY kill-switch)
    |--------------------------------------------------------------------------
    |
    | When TRUE (default) branch accounts keep the normal Branch feature:
    | they are auto-scoped to their own branch, get 403 on other branches'
    | records, have locked branch dropdowns, and a trimmed sidebar.
    |
    | When FALSE the branch restrictions are lifted GLOBALLY: branch accounts
    | can see / edit records for ANY branch (and pick any branch on forms).
    | Module access per account type is unchanged. Set via env
    | `BRANCH_RESTRICTIONS=false` and re-run `php artisan config:clear`.
    |
    | (Mjolnir/Cyd 2026-10-14: "temporarily disable the branch user
    | restrictions" so branch users can fix wrong data across branches.)
    */
    'branch_restrictions' => filter_var(
        env('BRANCH_RESTRICTIONS', true),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    |--------------------------------------------------------------------------
    | Per-user module grants
    |--------------------------------------------------------------------------
    |
    | Explicit, per-account grants of a single module, consulted by
    | ModuleGate BEFORE the role/tier rules. Deliberately NOT a role change: the
    | point of the yves card (Cyd 2026-11-26) is that one processor gains the
    | Agents Report while the other processors keep their current module set.
    |
    | Keep this list tiny. A growing per-user list means the tiers are wrong.
    |
    | Env-driven so the same mechanism can be exercised against a test account
    | without editing production ids:
    |   AGENT_REPORT_USER_GRANTS=273,999
    | Default is yves (273) only.
    */
    'agent_report_user_grants' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('AGENT_REPORT_USER_GRANTS', '273'))
    ))),

    /*
    | Per-user module DENIALS, the mirror of the grants above. Deny is
    | evaluated first, so an id on both lists is denied.
    |
    |   AGENT_REPORT_USER_DENIES=259,266,264
    | Default is empty — nobody is denied beyond what their tier already denies.
    */
    'agent_report_user_denies' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('AGENT_REPORT_USER_DENIES', ''))
    ))),
];
