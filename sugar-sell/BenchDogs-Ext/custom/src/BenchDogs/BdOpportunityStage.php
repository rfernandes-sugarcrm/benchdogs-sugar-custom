<?php

namespace Sugarcrm\Sugarcrm\custom\BenchDogs;

use BeanFactory;
use Sugarcrm\Sugarcrm\custom\Erp\OpportunityCloseAmountDecision;
use Throwable;

/** The customer's rule: an Opportunity's stage follows its primary quote's stage, both ways, except won or lost deals. */
class BdOpportunityStage
{
    /** The customer's map: quote_stage_dom key => sales_stage_dom key, in the quote's own order. */
    public const SALES_STAGE_FOR_QUOTE_STAGE = array(
        'Draft' => 'Prospecting',
        'In Estimating' => 'Estimating',
        'Priced' => 'Priced',
        'Delivered' => 'Proposal/Price Quote',
        'Negotiation' => 'Negotiation/Revision',
        'On Hold' => 'On Hold',
        'Verbal Commit' => 'Verbal commit/PO Pending',
        'Confirmed' => 'Prototype Ordered',
    );

    public const FIELD_QUOTE_STAGE = 'quote_stage';
    /** ERP-Core's flag on the one quote of an Opportunity whose total and stage the Opportunity takes. */
    public const FIELD_PRIMARY = 'erp_is_primary_quote';
    /** The Quotes link to its Opportunity (quotes_opportunities). */
    public const LINK_OPPORTUNITIES = 'opportunities';

    /** What follow() decided. */
    public const MOVED = 'moved';
    public const NO_STAGE_CHANGE = 'no_stage_change';
    /** A later save of the quote in this request moved its stage again; that save's own run decides. */
    public const SUPERSEDED = 'superseded';
    public const NOT_IN_MAP = 'not_in_map';
    public const NOT_PRIMARY = 'not_primary';
    public const NO_OPPORTUNITY = 'no_opportunity';
    public const CLOSED = 'closed';
    public const UNCHANGED = 'unchanged';
    public const STAGE_NOT_SERVED = 'stage_not_served';

    private const PREFIX = 'Bench Dogs Opportunity stage: ';

    /**
     * after_save on Quotes. Moves nothing on any failure, which is logged; the quote's save goes on.
     * @param object $bean
     * @param string $event
     * @param array $arguments
     */
    public function afterSave($bean, $event = '', $arguments = array()): void
    {
        try {
            self::follow($bean, is_array($arguments) ? $arguments : array());
        } catch (Throwable $e) {
            self::logger()?->error(self::PREFIX . 'quote ' . (string) ($bean->id ?? '?') . ' changed stage, but its'
                . ' Opportunity was left as it is, it could not be read or saved: ' . $e->getMessage());
        }
    }

    /**
     * Moves the quote's Opportunity to the stage the map gives the stage this save stored, and says what it decided.
     * @param object $quote the quote as after_save receives it
     * @param array $arguments after_save's arguments: isUpdate and dataChanges
     */
    public static function follow($quote, array $arguments): string
    {
        $stage = self::changedStage($arguments);
        if ($stage === null) {
            return self::NO_STAGE_CHANGE;
        }
        if (trim((string) ($quote->{self::FIELD_QUOTE_STAGE} ?? '')) !== $stage) {
            return self::SUPERSEDED;
        }
        if (!isset(self::SALES_STAGE_FOR_QUOTE_STAGE[$stage])) {
            return self::NOT_IN_MAP;
        }
        if (empty($quote->{self::FIELD_PRIMARY})) {
            return self::NOT_PRIMARY;
        }
        $target = self::SALES_STAGE_FOR_QUOTE_STAGE[$stage];
        $quoteId = (string) ($quote->id ?? '');

        $opportunity = self::opportunityOf($quote);
        if ($opportunity === null) {
            self::logger()?->info(self::PREFIX . 'quote ' . $quoteId . ' moved to ' . $stage . ', but it is linked to'
                . ' no single Opportunity that could be read; nothing moved');

            return self::NO_OPPORTUNITY;
        }
        $current = (string) ($opportunity->sales_stage ?? '');
        if (OpportunityCloseAmountDecision::isTerminal($current)) {
            return self::CLOSED;
        }
        if ($current === $target) {
            return self::UNCHANGED;
        }

        $lists = self::appListStrings();
        $stages = $lists['sales_stage_dom'] ?? null;
        if (!is_array($stages) || !array_key_exists($target, $stages)) {
            self::logger()?->warn(self::PREFIX . 'quote ' . $quoteId . ' moved to ' . $stage . ', but ' . $target
                . ' is not a sales_stage_dom key on this instance; Opportunity ' . (string) ($opportunity->id ?? '')
                . ' stays at ' . $current);

            return self::STAGE_NOT_SERVED;
        }
        $probabilities = $lists['sales_probability_dom'] ?? null;

        $opportunity->sales_stage = $target;
        // In Revenue Line Items mode a bare sales_stage save is dropped; the cascade field is how the stage persists.
        $opportunity->sales_stage_cascade = $target;
        if (is_array($probabilities) && isset($probabilities[$target]) && is_numeric($probabilities[$target])) {
            $opportunity->probability = max(0, min(100, (int) $probabilities[$target]));
        }
        $opportunity->save();

        self::logger()?->info(self::PREFIX . 'Opportunity ' . (string) ($opportunity->id ?? '') . ' moved from '
            . $current . ' to ' . $target . ' at ' . var_export($opportunity->probability ?? null, true)
            . ': its primary quote ' . $quoteId . ' moved to ' . $stage);

        return self::MOVED;
    }

    /** After the save only dataChanges still holds the stage before it, so an update with a known old stage is the only change to follow. */
    private static function changedStage(array $arguments): ?string
    {
        if (($arguments['isUpdate'] ?? false) !== true) {
            return null;
        }
        $changes = $arguments['dataChanges'] ?? null;
        if (!is_array($changes)) {
            return null;
        }
        foreach ($changes as $change) {
            if (!is_array($change) || ($change['field_name'] ?? '') !== self::FIELD_QUOTE_STAGE) {
                continue;
            }
            $before = is_scalar($change['before'] ?? null) ? trim((string) $change['before']) : '';
            $after = is_scalar($change['after'] ?? null) ? trim((string) $change['after']) : '';

            return ($before === '' || $after === '' || $before === $after) ? null : $after;
        }

        return null;
    }

    /** The one Opportunity the quote is linked to, read fresh; null when the link names none, several, or one not found. */
    private static function opportunityOf($quote)
    {
        $link = self::LINK_OPPORTUNITIES;
        if (!$quote->load_relationship($link) || !is_object($quote->{$link})) {
            return null;
        }
        $ids = $quote->{$link}->get();
        if (!is_array($ids) || count($ids) !== 1) {
            return null;
        }
        // Link2::get() keys are not always numeric.
        $id = (string) reset($ids);
        if ($id === '') {
            return null;
        }
        $opportunity = BeanFactory::retrieveBean('Opportunities', $id, array('use_cache' => false));

        return $opportunity ?: null;
    }

    /** The application lists in the saving user's language; the request's own copy when they cannot be loaded. */
    private static function appListStrings(): array
    {
        $language = $GLOBALS['current_language'] ?? ($GLOBALS['sugar_config']['default_language'] ?? 'en_us');
        $language = is_string($language) && trim($language) !== '' ? trim($language) : 'en_us';
        if (function_exists('return_app_list_strings_language')) {
            $lists = return_app_list_strings_language($language);
            if (is_array($lists)) {
                return $lists;
            }
        }
        $fallback = $GLOBALS['app_list_strings'] ?? array();

        return is_array($fallback) ? $fallback : array();
    }

    /** Sugar's logger, or null when the request has none. */
    private static function logger(): ?object
    {
        return isset($GLOBALS['log']) && is_object($GLOBALS['log']) ? $GLOBALS['log'] : null;
    }
}
