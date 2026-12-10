<?php

namespace Sugarcrm\Sugarcrm\custom\Erp;

/**
 * Decides - and only decides - what an Opportunity's Forecasted Likely should become when it is being closed. (decision 140, decision 176)
 */
class OpportunityCloseAmountDecision
{
    /** Sales stages that mean "this pursuit is over". */
    public const TERMINAL_SALES_STAGES = ['Closed Won', 'Closed Lost'];

    public const ACTION_WRITE = 'write';
    public const ACTION_PRESERVE = 'preserve';
    public const ACTION_SKIP = 'skip';

    /**
     * previous_stage_known: bool, previous_sales_stage: ?string, new_sales_stage: ?string, using_revenue_line_items: bool, submitted_total: int|float|null, current_forecasted_likely: mixed.
     * @param array{
     * @return array{action:
     */
    public static function decide(array $input): array
    {
        $previous = (string) ($input['previous_sales_stage'] ?? '');
        $new = (string) ($input['new_sales_stage'] ?? '');

        // A real transition only.
        if (!self::isTerminal($new)) {
            return self::result(self::ACTION_SKIP, 'new stage is not terminal', null);
        }
        if (self::isTerminal($previous)) {
            return self::result(self::ACTION_SKIP, 'already terminal before this save', null);
        }

        // A transition can only be asserted against a known previous stage, and before_save has exactly one source for that: fetched_row.
        if (empty($input['previous_stage_known'])) {
            return self::result(
                self::ACTION_PRESERVE,
                'previous stage unknown (no fetched_row) - cannot tell a close from a re-save',
                null
            );
        }

        // In Revenue Line Items mode the RLIs are the forecast and Opportunity amount is a roll-up Sugar itself maintains.
        if (!empty($input['using_revenue_line_items'])) {
            return self::result(self::ACTION_SKIP, 'revenue line items mode owns the amount', null);
        }

        $submitted = $input['submitted_total'] ?? null;

        // "Nothing was submitted" and "zero was submitted" are different facts.
        if ($submitted === null) {
            return self::result(
                self::ACTION_PRESERVE,
                'no submitted total is derivable - decision 176 rules the partial-submit case only',
                null
            );
        }
        if ((!is_int($submitted) && !is_float($submitted)) || !is_finite((float) $submitted)) {
            return self::result(self::ACTION_PRESERVE, 'submitted total is not a finite number', null);
        }

        $amount = round((float) $submitted, 2);

        // A submitted total of exactly 0.00 is a different animal from an absent one, and it is still not written.
        if ($amount === 0.0) {
            return self::result(
                self::ACTION_PRESERVE,
                'submitted total is exactly 0.00 - unruled by 176, escalated rather than zeroed',
                null
            );
        }

        $current = $input['current_forecasted_likely'] ?? null;
        if (is_numeric($current) && round((float) $current, 2) === $amount) {
            return self::result(self::ACTION_SKIP, 'Forecasted Likely already equals the submitted total', $amount);
        }

        return self::result(self::ACTION_WRITE, 'closed at the submitted total (decisions 140/176)', $amount);
    }

    public static function isTerminal(?string $stage): bool
    {
        return in_array((string) $stage, self::TERMINAL_SALES_STAGES, true);
    }

    /** @return array{action: */
    private static function result(string $action, string $reason, ?float $amount): array
    {
        return ['action' => $action, 'reason' => $reason, 'amount' => $amount];
    }
}
