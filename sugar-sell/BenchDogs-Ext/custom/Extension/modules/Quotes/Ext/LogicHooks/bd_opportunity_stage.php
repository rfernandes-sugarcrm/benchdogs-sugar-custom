<?php

/** An Opportunity's sales stage follows its primary quote's stage; after ERP-Core publishes the quote's total (20). */
$hook_array['after_save'][] = array(
    25,
    'Bench Dogs: the Opportunity follows its primary quote\'s stage',
    null,
    'Sugarcrm\\Sugarcrm\\custom\\BenchDogs\\BdOpportunityStage',
    'afterSave',
);
