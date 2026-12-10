#!/usr/bin/env python3
"""This package turns on ERP-Core's Product Group for a new product on a quote line, and does nothing else.

ERP-Core draws a Product Group picker under the product of a new-product line (one with no catalog part), with its
chip and red badge, and ERP-Epicor refuses such a line saved, or a quote sent to estimation, with no group. Since
ERP-Epicor 1.2.147 all of that is off unless the Products ``category_id`` field definition carries the property
``erp_product_group_picker`` set to ``true``. ERP-Epicor's ``ErpNewProductLine::PRODUCT_GROUP_SWITCH`` names it on the
server, and ERP-Core's ``quote-data-relate`` and ``quote-data-editablelistbutton`` fields read the same name from
the module metadata in the browser. This package keeps what its tenants had, so it sets it.

The name is written here rather than read from ERP-Epicor because that repository is not checked out beside this
one. Its own suite holds a copy of the file below (``ERP-Core/tests/support/customer-rules``) and checks it against
the constant, and runs it through Sugar's own Sidecar both ways.

Run:  python3 -m pytest scripts/tests/test_product_group_picker_switch.py

IF IT WERE BROKEN you would see: the file missing (the picker and the refusals gone from this package's tenants on ERP-Epicor
1.2.147); the property set to anything but the boolean ``true`` (both readers accept only that); a whole
``category_id`` definition assigned (the stock field's type and group replaced); a second field or key touched; or a
plain file name, which Sugar merges before a fragment that assigns the whole field.
"""
from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PACKAGE = ROOT / "sugar-sell" / "BenchDogs-Ext"
SWITCH_FILE = PACKAGE / "custom/Extension/modules/Products/Ext/Vardefs/_override_bd_product_group_picker.php"

#: ERP-Epicor's ErpNewProductLine::PRODUCT_GROUP_SWITCH (see the docstring for why it is written here).
SWITCH = "erp_product_group_picker"

#: Stock Products.category_id, SugarEnt 26.1.0 modules/Products/vardefs.php lines 275-282.
STOCK_CATEGORY_ID = {
    "name": "category_id",
    "vname": "LBL_CATEGORY",
    "type": "id",
    "group": "category_name",
    "reportable": True,
    "comment": "Product category",
}

#: Includes the file the way Sugar merges an Ext/Vardefs fragment: over the module's own $dictionary.
PROBE = (
    "$dictionary = array('Product' => array('fields' => array('category_id' => json_decode($argv[2], true))));"
    " $before = $dictionary; include $argv[1];"
    " echo json_encode(array('after' => $dictionary, 'before' => $before));"
)


def merged() -> dict:
    out = subprocess.run(["php", "-r", PROBE, str(SWITCH_FILE), json.dumps(STOCK_CATEGORY_ID)],
                         capture_output=True, text=True, check=True)
    return json.loads(out.stdout)


class TheSwitchFileShips(unittest.TestCase):
    def test_the_file_is_in_the_package_and_merges_after_the_plain_fragments(self):
        self.assertTrue(SWITCH_FILE.is_file(), f"{SWITCH_FILE.relative_to(ROOT)} is missing")
        # Sugar merges `_override` fragments after the plain ones in the same directory.
        shipped = sorted(p.name for p in SWITCH_FILE.parent.glob("*.php"))
        self.assertIn(SWITCH_FILE.name, [name for name in shipped if name.startswith("_override")], shipped)


@unittest.skipUnless(shutil.which("php"), "requires php")
class TheSwitchFileSetsTheSwitch(unittest.TestCase):
    def test_category_id_carries_the_switch_as_true(self):
        field = merged()["after"]["Product"]["fields"]["category_id"]
        self.assertIs(field.get(SWITCH), True, field)

    def test_nothing_else_of_the_stock_field_changes(self):
        field = dict(merged()["after"]["Product"]["fields"]["category_id"])
        field.pop(SWITCH, None)
        self.assertEqual(field, STOCK_CATEGORY_ID)

    def test_no_other_field_or_module_is_touched(self):
        result = merged()
        self.assertEqual(list(result["after"]), ["Product"])
        self.assertEqual(list(result["after"]["Product"]), ["fields"])
        self.assertEqual(list(result["after"]["Product"]["fields"]), ["category_id"])

    def test_the_file_is_one_assignment_of_one_key(self):
        code = "\n".join(line for line in SWITCH_FILE.read_text(encoding="utf-8").splitlines()
                         if line.strip() and not line.lstrip().startswith(("//", "<?php")))
        self.assertEqual(code, f"$dictionary['Product']['fields']['category_id']['{SWITCH}'] = true;")


if __name__ == "__main__":
    unittest.main()
