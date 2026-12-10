<?php

/**
 * rc135: the Opportunity's sales stage follows its primary quote's stage, EXECUTED.
 *
 * Run:  BD_ERP_AUTOLOADER=<ERP-Core/tests/support/sugar_autoloader.php of an ERP-Epicor >= 1.2.4 checkout>
 *         php scripts/tests/bd_opportunity_stage_test.php
 *       (scripts/tests/test_php_suites.py runs it with the sibling checkout's autoloader when present, else the pin
 *       under fixtures/shared-sugar/)
 * Exit: 0 all passed, 1 one or more failed.
 *
 * The customer's rule: when a save changes the stage of the quote that is its Opportunity's primary quote, the
 * Opportunity moves to the stage the table gives, forward or back, with that stage's probability from the tenant's
 * own sales_probability_dom. The three stages an order puts a quote in (Partially Fulfilled, Closed Accepted, Closed
 * Lost) are left to Partial Fulfillment and ERP-Core, which move the Opportunity for them; a Closed Won or Closed Lost
 * Opportunity is never moved. Every save path runs it: a seller's save and the integration's REST writes alike.
 *
 * The table is written out by hand below from the keys read on the customer's staging and production Sugars
 * (identical on both), not from the class's constant, so a row changed in the class is seen here. The dropdowns are
 * the ones read there too: Quote Delivered (Proposal/Price Quote) at the string "30" and Priced at the string "25"
 * (the Dropdown Editor's values), the rest numbers.
 *
 * The hook runs on after_save, where Sugar has already copied the saved values into fetched_row (SugarBean::saveData),
 * so the stage the quote had before the save is read from the save's dataChanges, in the shape DBManager::
 * getStateChanges() builds it: field_name, data_type, before, after. A create, and a save of a bean that was never
 * read back (no fetched_row), report every field with before null: neither is a stage change.
 *
 * Only Sugar's BeanFactory, logger and language loader are faked. The closed-stage rule is ERP-Core's REAL
 * OpportunityCloseAmountDecision, found through ERP-Core's own autoloader stand-in. BeanFactory COUNTS every read and
 * every Opportunity counts its saves, so "nothing is read" and "nothing is written" are observable.
 *
 * IF IT WERE BROKEN you would see:
 *   a "T" row FAIL - that quote stage moves its Opportunity to the wrong stage, or not at all;
 *   "B1 the move back" FAIL - the Opportunity only ever moves forward;
 *   "P1/P2 not primary" FAIL - a second quote on the deal drags its Opportunity around;
 *   "C1/C2 closed" FAIL - a won or lost deal is reopened by a quote edit;
 *   "I1-I3 the integration's stages" FAIL - this hook fights Partial Fulfillment's and ERP-Core's own moves;
 *   "R1 probability" FAIL - the package default (25) is written over the tenant's own 30;
 *   "N1-N5 no stage change" FAIL - an unrelated quote save resets a stage a seller set on the Opportunity;
 *   "U1 the Opportunity is already there" FAIL - a save with nothing to change still writes the Opportunity;
 *   "F1-F4 a failed read" FAIL - a broken link or read moves a guessed Opportunity, or fails the quote's save.
 */

namespace {
    use Sugarcrm\Sugarcrm\custom\BenchDogs\BdOpportunityStage;

    $erpAutoloader = (string) getenv('BD_ERP_AUTOLOADER');
    if ($erpAutoloader === '' || !is_file($erpAutoloader)) {
        fwrite(STDERR, "BD_ERP_AUTOLOADER must name ERP-Core's tests/support/sugar_autoloader.php\n");
        exit(2);
    }
    require $erpAutoloader;

    $checks = 0;
    $failed = 0;

    function check(string $name, bool $ok, string $why = ''): void
    {
        global $checks, $failed;
        $checks++;
        if ($ok) {
            echo "  pass {$name}\n";
            return;
        }
        $failed++;
        echo "  FAIL {$name}" . ($why !== '' ? ": {$why}" : '') . "\n";
    }

    function finish(): void
    {
        global $checks, $failed;
        echo "\n{$checks} checks, {$failed} failed\n";
        exit($failed === 0 ? 0 : 1);
    }

    class BdTestLog
    {
        public $lines = array();

        public function __call($level, $args)
        {
            $this->lines[] = array($level, (string) ($args[0] ?? ''));
        }

        public function at(string $level): array
        {
            $out = array();
            foreach ($this->lines as $line) {
                if ($line[0] === $level) {
                    $out[] = $line[1];
                }
            }

            return $out;
        }
    }
    $GLOBALS['log'] = new BdTestLog();

    class BdTestLink
    {
        public $ids;

        public function __construct(array $ids)
        {
            $this->ids = $ids;
        }

        public function get()
        {
            return $this->ids;
        }
    }

    /** A quote as the after_save hook receives it: its stored fields, and the ids its opportunities link holds. */
    #[AllowDynamicProperties]
    class BdTestQuote
    {
        public $module_dir = 'Quotes';
        /** The ids the quotes_opportunities link holds; null when Sugar cannot load the link. */
        public $opportunityIds = array();

        public function __construct(array $fields)
        {
            foreach ($fields as $k => $v) {
                $this->$k = $v;
            }
        }

        public function load_relationship($name)
        {
            if ($name !== 'opportunities' || $this->opportunityIds === null) {
                return false;
            }
            $this->opportunities = new BdTestLink($this->opportunityIds);

            return true;
        }
    }

    /** An Opportunity as BeanFactory::retrieveBean serves it; save() records what it was saved with. */
    #[AllowDynamicProperties]
    class BdTestOpportunity
    {
        public $module_dir = 'Opportunities';
        public $saves = array();

        public function __construct(array $fields)
        {
            foreach ($fields as $k => $v) {
                $this->$k = $v;
            }
        }

        public function save($check_notify = false)
        {
            $this->saves[] = array(
                'sales_stage' => $this->sales_stage ?? null,
                'sales_stage_cascade' => $this->sales_stage_cascade ?? null,
                'probability' => $this->probability ?? null,
                'amount' => $this->amount ?? null,
                'forecasted_likely' => $this->forecasted_likely ?? null,
            );

            return $this->id;
        }
    }

    class BeanFactory
    {
        public static $beans = array();
        public static $reads = array();
        public static $params = array();
        public static $throw = false;

        public static function retrieveBean($module, $id = null, $params = array(), $deleted = true)
        {
            self::$reads[] = $module . ':' . $id;
            self::$params[] = $params;
            if (self::$throw) {
                throw new RuntimeException("database failure reading {$module} {$id}");
            }
            $bean = self::$beans[$module][$id] ?? null;
            if ($bean === null || ($deleted && !empty($bean->deleted))) {
                return null;
            }

            return $bean;
        }
    }

    /** Sugar's include/utils.php loader, answering with the tenant's lists for every language. */
    function return_app_list_strings_language($language, $useCache = true)
    {
        $GLOBALS['bd_test_languages_asked'][] = $language;

        return $GLOBALS['bd_test_lists'];
    }

    /** The customer's sales stage list and probabilities as read on staging (2026-12-03), written out by hand. */
    function bdMeasuredLists(): array
    {
        return array(
            'sales_stage_dom' => array(
                'Prospecting' => 'Qualifying_Designing',
                'Estimating' => 'Estimating',
                'Priced' => 'Priced',
                'Proposal/Price Quote' => 'Quote Delivered',
                'Negotiation/Revision' => 'Negotiation/Revision',
                'Verbal commit/PO Pending' => 'Verbal commit/PO Pending',
                'Prototype Ordered' => 'Confirmed',
                'Partial Production Ordered' => 'Partial Production Ordered',
                'On Hold' => 'On Hold',
                'Closed Won' => 'Closed Won',
                'Closed Lost' => 'Closed Lost',
            ),
            'sales_probability_dom' => array(
                'Prospecting' => 10,
                'Estimating' => 20,
                'Priced' => '25',
                'Proposal/Price Quote' => '30',
                'Negotiation/Revision' => 50,
                'Verbal commit/PO Pending' => 75,
                'Prototype Ordered' => 80,
                'Partial Production Ordered' => 90,
                'On Hold' => 5,
                'Closed Won' => 100,
                'Closed Lost' => 0,
            ),
        );
    }

    function bdReset(): void
    {
        BeanFactory::$beans = array();
        BeanFactory::$reads = array();
        BeanFactory::$params = array();
        BeanFactory::$throw = false;
        $GLOBALS['log']->lines = array();
        $GLOBALS['bd_test_lists'] = bdMeasuredLists();
        $GLOBALS['bd_test_languages_asked'] = array();
        $GLOBALS['current_language'] = 'en_us';
    }

    /** The Opportunity under test, at $stage, held by BeanFactory. */
    function bdOpportunity(string $stage, $probability, string $id = 'opp-1'): BdTestOpportunity
    {
        $opportunity = new BdTestOpportunity(array(
            'id' => $id,
            'name' => 'SAIQA stage follows quote',
            'sales_stage' => $stage,
            'probability' => $probability,
            'forecasted_likely' => '456.200000',
            'amount' => '45.620000',
            'deleted' => 0,
        ));
        BeanFactory::$beans['Opportunities'][$id] = $opportunity;

        return $opportunity;
    }

    /** The primary quote on opp-1, now at $stage. */
    function bdQuote(string $stage, array $more = array()): BdTestQuote
    {
        $quote = new BdTestQuote($more + array(
            'id' => 'q-1',
            'name' => 'SAIQA quote',
            'quote_stage' => $stage,
            'erp_is_primary_quote' => true,
            'deleted' => 0,
        ));
        $quote->opportunityIds = array('opp-1');

        return $quote;
    }

    /** The after_save arguments of an update that changed quote_stage from $before to $after, as Sugar builds them. */
    function bdUpdate($before, $after, array $alsoChanged = array()): array
    {
        $changes = array();
        if ($before !== $after || $before === null) {
            $changes['quote_stage'] = array(
                'field_name' => 'quote_stage',
                'data_type' => 'enum',
                'before' => $before,
                'after' => $after,
            );
        }
        foreach ($alsoChanged as $field => $pair) {
            $changes[$field] = array('field_name' => $field, 'data_type' => 'varchar', 'before' => $pair[0],
                'after' => $pair[1]);
        }

        return array('isUpdate' => true, 'dataChanges' => $changes, 'stateChanges' => $changes);
    }

    /** Runs the registered entry point as Sugar calls it; returns what follow() decided, or null when it threw out. */
    function bdSave(BdTestQuote $quote, array $arguments): ?string
    {
        try {
            (new BdOpportunityStage())->afterSave($quote, 'after_save', $arguments);
        } catch (Throwable $e) {
            return null;
        }

        return 'returned';
    }

    $package = __DIR__ . '/../../sugar-sell/BenchDogs-Ext';
    // The package root is the tenant's docroot as far as these files know: the autoloader finds custom/src from here.
    chdir(realpath($package));
    $classFile = 'custom/src/BenchDogs/BdOpportunityStage.php';
    $class = 'Sugarcrm\\Sugarcrm\\custom\\BenchDogs\\BdOpportunityStage';
    check('the class ships where Sugar autoloads its namespace (custom/src/BenchDogs)', is_file($classFile), $classFile);
    check('the class loads through the autoloader, with no require', class_exists($class));
    if (!class_exists($class)) {
        finish();
    }
    check('ERP-Core\'s closed-stage rule is the real one, found by the autoloader',
        class_exists('Sugarcrm\\Sugarcrm\\custom\\Erp\\OpportunityCloseAmountDecision'));

    // ── H. the registration: one after_save entry on Quotes, after ERP-Core's amount refresh (its weight is 20) ────
    $hookFile = 'custom/Extension/modules/Quotes/Ext/LogicHooks/bd_opportunity_stage.php';
    $hook_array = array();
    if (is_file($hookFile)) {
        include $hookFile;
    }
    $hooks = $hook_array['after_save'] ?? array();
    check('H1 one after_save entry calls BdOpportunityStage::afterSave, and nothing else is registered',
        count($hooks) === 1 && ($hooks[0][3] ?? '') === $class && ($hooks[0][4] ?? '') === 'afterSave'
        && count($hook_array) === 1, json_encode($hook_array));
    check('H2 it runs after ERP-Core publishes the primary quote\'s total onto the Opportunity (weight 20)',
        is_int($hooks[0][0] ?? null) && $hooks[0][0] > 20, json_encode($hooks));
    check('H3 the file only registers: it declares no class (Sugar merges it into one hook file)',
        strpos((string) @file_get_contents($hookFile), 'class ') === false);

    // ── T. the table: each of the eight quote stages, from the stage before it, moves its Opportunity ───────────
    // (quote stage before, quote stage after, the Opportunity's stage before, the stage and probability it ends at)
    $table = array(
        array('In Estimating', 'Draft', 'Estimating', 20, 'Prospecting', 10),
        array('Draft', 'In Estimating', 'Prospecting', 10, 'Estimating', 20),
        array('In Estimating', 'Priced', 'Estimating', 20, 'Priced', 25),
        array('Priced', 'Delivered', 'Priced', 25, 'Proposal/Price Quote', 30),
        array('Delivered', 'Negotiation', 'Proposal/Price Quote', 30, 'Negotiation/Revision', 50),
        array('Negotiation', 'On Hold', 'Negotiation/Revision', 50, 'On Hold', 5),
        array('Negotiation', 'Verbal Commit', 'Negotiation/Revision', 50, 'Verbal commit/PO Pending', 75),
        array('Verbal Commit', 'Confirmed', 'Verbal commit/PO Pending', 75, 'Prototype Ordered', 80),
    );
    foreach ($table as $i => list($from, $to, $oppBefore, $probBefore, $oppAfter, $probAfter)) {
        bdReset();
        $opportunity = bdOpportunity($oppBefore, $probBefore);
        $quote = bdQuote($to);
        $returned = bdSave($quote, bdUpdate($from, $to));
        $saved = $opportunity->saves[0] ?? array();
        check('T' . ($i + 1) . " {$from} -> {$to}: the Opportunity moves from {$oppBefore} to {$oppAfter} at "
            . "{$probAfter}, in one save", $returned === 'returned' && count($opportunity->saves) === 1
            && ($saved['sales_stage'] ?? null) === $oppAfter && ($saved['probability'] ?? null) === $probAfter,
            json_encode($opportunity->saves));
        check('T' . ($i + 1) . 'b the Revenue Line Items cascade carries the same stage, and Likely and Forecasted '
            . 'Likely are left to Sugar\'s formula and ERP-Core', ($saved['sales_stage_cascade'] ?? null) === $oppAfter
            && ($saved['amount'] ?? null) === '45.620000' && ($saved['forecasted_likely'] ?? null) === '456.200000',
            json_encode($saved));
    }
    check('T9 the eight rows are the whole table: every quote stage it moves on is one of the eight',
        array_keys(BdOpportunityStage::SALES_STAGE_FOR_QUOTE_STAGE) === array_column($table, 1)
        && array_values(BdOpportunityStage::SALES_STAGE_FOR_QUOTE_STAGE) === array_column($table, 4),
        json_encode(BdOpportunityStage::SALES_STAGE_FOR_QUOTE_STAGE));

    bdReset();
    $opportunity = bdOpportunity('Estimating', 20);
    bdSave(bdQuote('In Estimating'), bdUpdate('Draft', 'In Estimating'));
    check('T10 the Opportunity is read fresh (not from the request cache) and by the quote\'s own link',
        BeanFactory::$reads === array('Opportunities:opp-1') && (BeanFactory::$params[0]['use_cache'] ?? null) === false
        && $opportunity->saves === array(), json_encode(array(BeanFactory::$reads, BeanFactory::$params)));

    // ── B. both ways ────────────────────────────────────────────────────────────────────────────────────────────
    bdReset();
    $opportunity = bdOpportunity('Negotiation/Revision', 50);
    bdSave(bdQuote('Delivered'), bdUpdate('Negotiation', 'Delivered'));
    check('B1 the move back: Negotiation -> Delivered moves the Opportunity back to Quote Delivered at 30',
        count($opportunity->saves) === 1 && $opportunity->saves[0]['sales_stage'] === 'Proposal/Price Quote'
        && $opportunity->saves[0]['probability'] === 30, json_encode($opportunity->saves));
    bdReset();
    $opportunity = bdOpportunity('Prototype Ordered', 80);
    bdSave(bdQuote('Draft'), bdUpdate('Confirmed', 'Draft'));
    check('B2 all the way back: Confirmed -> Draft moves it back to Qualifying_Designing at 10',
        count($opportunity->saves) === 1 && $opportunity->saves[0]['sales_stage'] === 'Prospecting'
        && $opportunity->saves[0]['probability'] === 10, json_encode($opportunity->saves));
    bdReset();
    $opportunity = bdOpportunity('Partial Production Ordered', 90);
    bdSave(bdQuote('Confirmed'), bdUpdate('Partially Fulfilled', 'Confirmed'));
    check('B3 an open Opportunity at Partial Production Ordered follows a quote that moves to a stage of the table',
        count($opportunity->saves) === 1 && $opportunity->saves[0]['sales_stage'] === 'Prototype Ordered',
        json_encode($opportunity->saves));

    // ── P. only the primary quote moves its Opportunity ─────────────────────────────────────────────────────────
    $notPrimary = array('false' => false, "'0' (as read from the database)" => '0', '0' => 0, "''" => '',
        'null' => null);
    foreach ($notPrimary as $shape => $flag) {
        bdReset();
        $opportunity = bdOpportunity('Prospecting', 10);
        bdSave(bdQuote('Delivered', array('erp_is_primary_quote' => $flag)), bdUpdate('Draft', 'Delivered'));
        check("P1 a quote that is not the primary ({$shape}) moves nothing and reads nothing",
            $opportunity->saves === array() && BeanFactory::$reads === array(), json_encode(BeanFactory::$reads));
    }
    foreach (array("'1' (as read from the database)" => '1', '1' => 1, 'true' => true) as $shape => $flag) {
        bdReset();
        $opportunity = bdOpportunity('Prospecting', 10);
        bdSave(bdQuote('Delivered', array('erp_is_primary_quote' => $flag)), bdUpdate('Draft', 'Delivered'));
        check("P2 control: the primary quote ({$shape}) moves it",
            count($opportunity->saves) === 1 && $opportunity->saves[0]['sales_stage'] === 'Proposal/Price Quote');
    }

    // ── C. a won or lost deal is never moved ────────────────────────────────────────────────────────────────────
    foreach (array('Closed Won' => 100, 'Closed Lost' => 0) as $closed => $probability) {
        bdReset();
        $opportunity = bdOpportunity($closed, $probability);
        bdSave(bdQuote('Negotiation'), bdUpdate('Delivered', 'Negotiation'));
        check("C1 an Opportunity at {$closed} stays there when its primary quote moves",
            $opportunity->saves === array() && $opportunity->sales_stage === $closed,
            json_encode($opportunity->saves));
    }
    bdReset();
    $opportunity = bdOpportunity('Closed Won', 100);
    bdSave(bdQuote('Draft'), bdUpdate('Confirmed', 'Draft'));
    check('C2 not even all the way back to Draft', $opportunity->saves === array());

    // ── I. the stages an order puts a quote in are the integration's own writers' to follow ─────────────────────
    $integration = array(
        array('Confirmed', 'Partially Fulfilled', 'Prototype Ordered'),
        array('Partially Fulfilled', 'Closed Accepted', 'Partial Production Ordered'),
        array('Delivered', 'Closed Lost', 'Proposal/Price Quote'),
    );
    foreach ($integration as $i => list($from, $to, $oppStage)) {
        bdReset();
        $opportunity = bdOpportunity($oppStage, 80);
        bdSave(bdQuote($to), bdUpdate($from, $to));
        check('I' . ($i + 1) . " {$from} -> {$to} moves nothing and reads no Opportunity",
            $opportunity->saves === array() && BeanFactory::$reads === array(), json_encode(BeanFactory::$reads));
    }

    // ── R. the probability is the tenant's own, from sales_probability_dom ──────────────────────────────────────
    bdReset();
    $opportunity = bdOpportunity('Priced', '25');
    bdSave(bdQuote('Delivered'), bdUpdate('Priced', 'Delivered'));
    check('R1 Quote Delivered takes the tenant\'s 30 (the string the Dropdown Editor saved), not the package\'s 25',
        ($opportunity->saves[0]['probability'] ?? null) === 30, json_encode($opportunity->saves));
    bdReset();
    $GLOBALS['bd_test_lists']['sales_probability_dom'] = array_map('strval',
        $GLOBALS['bd_test_lists']['sales_probability_dom']);
    $GLOBALS['bd_test_lists']['sales_probability_dom']['Negotiation/Revision'] = '45';
    $opportunity = bdOpportunity('Proposal/Price Quote', '30');
    bdSave(bdQuote('Negotiation'), bdUpdate('Delivered', 'Negotiation'));
    check('R2 an administrator\'s other probability is the one written (45, not the package\'s 50)',
        ($opportunity->saves[0]['probability'] ?? null) === 45, json_encode($opportunity->saves));
    bdReset();
    $GLOBALS['current_language'] = 'fr_FR';
    $opportunity = bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('In Estimating'), bdUpdate('Draft', 'In Estimating'));
    check('R3 the lists are the saving user\'s language\'s', $GLOBALS['bd_test_languages_asked'] !== array()
        && array_unique($GLOBALS['bd_test_languages_asked']) === array('fr_FR'),
        json_encode($GLOBALS['bd_test_languages_asked']));
    bdReset();
    unset($GLOBALS['bd_test_lists']['sales_probability_dom']['Priced']);
    $opportunity = bdOpportunity('Estimating', 20);
    bdSave(bdQuote('Priced'), bdUpdate('In Estimating', 'Priced'));
    check('R4 a stage with no probability in the list: the stage moves and the probability is left as it was '
        . '(none is made up)', count($opportunity->saves) === 1 && $opportunity->saves[0]['sales_stage'] === 'Priced'
        && $opportunity->saves[0]['probability'] === 20, json_encode($opportunity->saves));
    bdReset();
    unset($GLOBALS['bd_test_lists']['sales_stage_dom']['Priced']);
    $opportunity = bdOpportunity('Estimating', 20);
    bdSave(bdQuote('Priced'), bdUpdate('In Estimating', 'Priced'));
    check('R5 a target that is not a stage on this tenant: nothing is written, and the log names it',
        $opportunity->saves === array() && count($GLOBALS['log']->at('warn')) === 1,
        json_encode($GLOBALS['log']->lines));

    // ── N. only a real change of the quote's stage on this save ─────────────────────────────────────────────────
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('Delivered'), bdUpdate('Delivered', 'Delivered', array('name' => array('old', 'new'))));
    check('N1 a save that changes another field: nothing is read or written',
        $opportunity->saves === array() && BeanFactory::$reads === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    $quote = bdQuote('Delivered');
    bdSave($quote, array('isUpdate' => false, 'dataChanges' => bdUpdate(null, 'Delivered')['dataChanges']));
    check('N2 a create (every field before null): nothing moves', $opportunity->saves === array()
        && BeanFactory::$reads === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('Delivered'), bdUpdate(null, 'Delivered'));
    check('N3 an update of a bean never read back (no fetched_row, before null): nothing moves',
        $opportunity->saves === array() && BeanFactory::$reads === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('Delivered'), bdUpdate('', 'Delivered'));
    check('N4 a stage that was blank before: nothing moves (no stage to follow from)', $opportunity->saves === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('Delivered'), array('dataChanges' => bdUpdate('Draft', 'Delivered')['dataChanges']));
    check('N5 a save that does not say it is an update: nothing moves', $opportunity->saves === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('Negotiation'), bdUpdate('Draft', 'Delivered'));
    check('N6 the quote moved again after this save stored its stage (a later save decides): nothing moves',
        $opportunity->saves === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    $quote = bdQuote('Delivered');
    bdSave($quote, array('isUpdate' => true, 'dataChanges' => array(
        array('field_name' => 'quote_stage', 'data_type' => 'enum', 'before' => 'Draft', 'after' => 'Delivered'))));
    check('N7 the change is found by its field_name, however the list is keyed',
        count($opportunity->saves) === 1 && $opportunity->saves[0]['sales_stage'] === 'Proposal/Price Quote');

    // ── U. no write when the Opportunity is already at the stage ────────────────────────────────────────────────
    bdReset();
    $opportunity = bdOpportunity('Estimating', 15);
    bdSave(bdQuote('In Estimating'), bdUpdate('Draft', 'In Estimating'));
    check('U1 the Opportunity is already at Estimating (a seller set 15): nothing is written, its 15 stays',
        $opportunity->saves === array() && $opportunity->probability === 15);

    // ── F. a failed or ambiguous read moves nothing and never fails the quote's save ────────────────────────────
    foreach (array('no Opportunity' => array(), 'two Opportunities' => array('opp-1', 'opp-2'),
                 'an empty id' => array('')) as $shape => $ids) {
        bdReset();
        $opportunity = bdOpportunity('Prospecting', 10);
        bdOpportunity('Prospecting', 10, 'opp-2');
        $quote = bdQuote('Delivered');
        $quote->opportunityIds = $ids;
        bdSave($quote, bdUpdate('Draft', 'Delivered'));
        check("F1 {$shape} on the quote's link: nothing is read or written", $opportunity->saves === array()
            && BeanFactory::$reads === array(), json_encode(BeanFactory::$reads));
    }
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    $quote = bdQuote('Delivered');
    $quote->opportunityIds = null;
    bdSave($quote, bdUpdate('Draft', 'Delivered'));
    check('F2 a link Sugar cannot load: nothing is written', $opportunity->saves === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    $opportunity->deleted = 1;
    bdSave(bdQuote('Delivered'), bdUpdate('Draft', 'Delivered'));
    check('F3 a deleted Opportunity (retrieveBean answers none): nothing is written', $opportunity->saves === array());
    bdReset();
    $opportunity = bdOpportunity('Prospecting', 10);
    BeanFactory::$throw = true;
    $returned = bdSave(bdQuote('Delivered'), bdUpdate('Draft', 'Delivered'));
    check('F4 a read that throws: the quote\'s save goes on, nothing is written, and the error is logged',
        $returned === 'returned' && $opportunity->saves === array() && count($GLOBALS['log']->at('error')) === 1,
        json_encode($GLOBALS['log']->lines));

    // ── O. what the log says when it moves one ─────────────────────────────────────────────────────────────────
    bdReset();
    bdOpportunity('Prospecting', 10);
    bdSave(bdQuote('In Estimating'), bdUpdate('Draft', 'In Estimating'));
    $info = implode("\n", $GLOBALS['log']->at('info'));
    check('O1 the move is logged with the quote, the Opportunity and both stages',
        strpos($info, 'q-1') !== false && strpos($info, 'opp-1') !== false && strpos($info, 'Prospecting') !== false
        && strpos($info, 'Estimating') !== false, $info);

    finish();
}
