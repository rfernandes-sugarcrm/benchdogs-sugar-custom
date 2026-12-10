<?php

// Bench Dogs' fragment of ERP-Epicor's erp_opp_quote_defaults extension: a quote made by the Account's Create Opportunity &
// Quote starts as an Advanced Quote (Needs Price Estimate on). Only quote_type is set, so every other value stays ERP-Epicor's.
// The priority is above ERP-Epicor's 100, which is what makes this fragment win the key whatever order Sugar merges them in.
$erp_opp_quote_defaults[] = [
    'source' => 'benchdogs',
    'priority' => 200,
    'quote_type' => 'advanced_quote',
];
