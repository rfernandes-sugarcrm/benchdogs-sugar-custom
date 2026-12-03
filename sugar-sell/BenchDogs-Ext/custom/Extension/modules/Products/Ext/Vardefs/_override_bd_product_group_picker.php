<?php

// Turns on ERP-Core's Product Group for a new product on a quote line: the picker, its chip and badge, and the
// refusals of a line saved or a quote sent to estimation with no group. ERP-Core leaves it off; a release that does
// not read this key ignores it. `_override` so it merges after any fragment that sets the whole field.
$dictionary['Product']['fields']['category_id']['erp_product_group_picker'] = true;
