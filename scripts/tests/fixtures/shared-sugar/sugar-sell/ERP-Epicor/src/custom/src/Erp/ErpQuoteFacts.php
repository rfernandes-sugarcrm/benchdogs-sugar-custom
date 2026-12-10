<?php

namespace Sugarcrm\Sugarcrm\custom\Erp;

use BeanFactory;

/**
 * G380 / G381 (🔒 1724b) — what ERP-epicor sends about a quote, askable by anyone. (G379)
 *
 * The account-level facts every ERP package shares (its company, its lookups, its ship-tos) are ERP-Core's
 * ErpAccountFacts, which this class extends; only what Epicor alone knows is here.
 */
class ErpQuoteFacts extends ErpAccountFacts
{
    /**
     * The Epicor PartNum core will be sent for this quote line, '' when none.
     * @param SugarBean $line
     */
    public static function partNumber($line): string
    {
        if (!is_object($line)) {
            return '';
        }
        if (!empty($line->product_template_id)) {
            return self::templatePartNumber((string) $line->product_template_id);
        }

        return (string) ($line->mft_part_num ?? '');
    }

    /** A catalog product's Epicor PartNum, '' when the product is missing or carries no key. (G379, G382) */
    public static function templatePartNumber(string $templateId): string
    {
        $product = BeanFactory::retrieveBean('ProductTemplates', $templateId);
        if ($product) {
            $display = (string) ($product->erp_display_sync_key ?? '');
            if (trim($display) !== '') {
                return $display;
            }
            $scoped = trim((string) ($product->erp_sync_key ?? ''));
            $cut = strpos($scoped, '__');

            return $cut === false ? '' : trim(substr($scoped, $cut + 2));
        }

        return '';
    }

    /**
     * The Epicor product group (ProdCode) of a line's catalog part, '' for a free-text line, a part with no category, or a category with no code. (🔒 1710b)
     * @param SugarBean $line
     */
    public static function productGroup($line): string
    {
        if (!is_object($line) || empty($line->product_template_id)) {
            return '';
        }
        $template = BeanFactory::retrieveBean('ProductTemplates', (string) $line->product_template_id);
        $categoryId = $template ? trim((string) ($template->category_id ?? '')) : '';
        if ($categoryId === '') {
            return '';
        }
        $category = BeanFactory::retrieveBean('ProductCategories', $categoryId);

        return $category ? trim((string) ($category->erp_display_sync_key ?? '')) : '';
    }

    /**
     * G530 — the most characters the ERP takes in the quote's Reference (Epicor QuoteHed.Reference), 0 when the field states none.
     * @param SugarBean|null $quote
     */
    public static function referenceMaxLength($quote = null): int
    {
        $def = null;
        if (is_object($quote) && isset($quote->field_defs) && is_array($quote->field_defs)) {
            $def = $quote->field_defs['erp_reference'] ?? null;
        } elseif (isset($GLOBALS['dictionary']['Quote']['fields']['erp_reference'])) {
            $def = $GLOBALS['dictionary']['Quote']['fields']['erp_reference'];
        }
        $max = is_array($def) ? (int) ($def['erp_max_length'] ?? 0) : 0;

        return $max > 0 ? $max : 0;
    }

    /**
     * G530 — the length the ERP will count for a Reference: characters, not bytes ("MÜNCHEN by" is 10), of the value as core sends it.
     */
    public static function referenceLength(string $reference): int
    {
        return mb_strlen(trim($reference), 'UTF-8');
    }

    /**
     * G569 (🔒 1912b): does this quote's ERP company refuse to order a quote with no FOB whose customer has no ERP default FOB either?
     * @param SugarBean $quote
     */
    public static function orderRequiresFob($quote): bool
    {
        return self::companySwitchIsOn($quote, 'erp_order_requires_fob');
    }

    /**
     * One read of a per-company ordering switch: the quote's billing account's ERP company, and what "on" is.
     * @param SugarBean $quote
     */
    private static function companySwitchIsOn($quote, string $field): bool
    {
        if (!is_object($quote) || empty($quote->billing_account_id)) {
            return false;
        }
        $account = BeanFactory::retrieveBean('Accounts', $quote->billing_account_id);
        if (!$account || empty($account->erp_companies_accountserp_companies_ida)) {
            return false;
        }
        $company = BeanFactory::retrieveBean('ERP_Companies', $account->erp_companies_accountserp_companies_ida);
        if (!$company) {
            return false;
        }

        // Sugar serves a bool as true/false, '1'/'0' or 1/0 depending on the read path; '0' must not read as on.
        return in_array($company->{$field} ?? false, array(true, 1, '1', 'true', 'on'), true);
    }
}
