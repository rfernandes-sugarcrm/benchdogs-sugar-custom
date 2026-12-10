<?php

// Epicor's values for Create Opportunity & Quote (the extension point is ErpOppQuoteDefaults). A new quote is a
// Sales Order and starts with no lines; the placeholder values apply only when seed_placeholder is true.
$erp_opp_quote_defaults[] = [
    'source' => 'erp_epicor',
    'priority' => 100,
    // G392 (owner, 2026-09-23): *"create a quote and opperunity shoudl create a quote in sales order type not advanced"*.
    'quote_type' => 'sales_order',
    'seed_placeholder' => false,
    'placeholder_name' => 'Engineered to order — scope to be defined in estimating',
    // The free-text PartNum the placeholder line carries to Epicor.
    'placeholder_part' => 'ETO-PENDING',
    // The identity stamp ErpGoverningTotal reads to retire the line once estimating has answered.
    'placeholder_line_flags' => ['erp_estimation_placeholder' => true],
    'opportunity_revenue_line' => false,
];
