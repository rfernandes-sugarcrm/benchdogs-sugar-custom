<?php

namespace Sugarcrm\Sugarcrm\custom\Erp;

use BeanFactory;

/**
 * What any ERP package asks of an Account and its ERP records: the account's ERP company, the ERP lookups it names,
 * its active ship-tos and the one a new quote takes. Nothing here names an ERP; an ERP package extends this class
 * with the facts only it knows (Epicor's is ErpQuoteFacts).
 */
class ErpAccountFacts
{
    /**
     * The ERP lookups billing_account_name's populate_list copies from the Account onto a Quote besides its company: Billing Terms, FOB and Ship Via.
     */
    const ACCOUNT_LOOKUPS_ON_QUOTE = array(
        'erp_billing_termserp_lookupvalues_idb' => array(
            'erp_quotes_billing_terms',
            'erp_quotes_billing_termserp_lookupvalues_idb',
            'erp_quotes_billing_terms_name',
        ),
        'erp_foberp_lookupvalues_idb' => array(
            'erp_quotes_fob',
            'erp_quotes_foberp_lookupvalues_idb',
            'erp_quotes_fob_name',
        ),
        'erp_ship_viaerp_lookupvalues_idb' => array(
            'erp_quotes_ship_via',
            'erp_quotes_ship_viaerp_lookupvalues_idb',
            'erp_quotes_ship_via_name',
        ),
    );

    /**
     * G474 — the five address lines core-ShippingAddresses' populate_list copies from a picked ShippingAddress onto the quote (same names on both modules).
     */
    const SHIP_TO_ADDRESS_FIELDS = array(
        'shipping_address_street',
        'shipping_address_city',
        'shipping_address_state',
        'shipping_address_postalcode',
        'shipping_address_country',
    );

    /**
     * The quote's ERP company code (e.g).
     * @param SugarBean $quote
     */
    public static function companyCode($quote): string
    {
        if (!is_object($quote) || empty($quote->billing_account_id)) {
            return '';
        }
        $account = BeanFactory::retrieveBean('Accounts', $quote->billing_account_id);

        return self::companyOfAccount($account ?: null);
    }

    /**
     * The ERP company code of an Account, '' when it has no company relate or the company record cannot be found.
     * @param SugarBean|null $account
     */
    public static function companyOfAccount($account): string
    {
        $company = self::companyRecordOfAccount($account);

        return $company ? (string) ($company->erp_sync_key ?? '') : '';
    }

    /**
     * G435 - the Account's ERP_Companies record (the erp_companies_accounts relate), null when it has none or the record cannot be found.
     * @param SugarBean|null $account
     * @return SugarBean|null
     */
    public static function companyRecordOfAccount($account)
    {
        if (!$account || empty($account->erp_companies_accountserp_companies_ida)) {
            return null;
        }

        $company = BeanFactory::retrieveBean('ERP_Companies', $account->erp_companies_accountserp_companies_ida);

        return $company ?: null;
    }

    /**
     * G455 — the ERP_LookupValues record (payment terms, FOB) an Account's relate id field names.
     * @param SugarBean|null $account
     * @param string $idField
     * @return SugarBean|null
     */
    public static function lookupRecordOfAccount($account, string $idField)
    {
        $id = $account ? trim((string) ($account->{$idField} ?? '')) : '';
        if ($id === '') {
            return null;
        }
        $lookup = BeanFactory::retrieveBean('ERP_LookupValues', $id);

        return ($lookup && !empty($lookup->id) && empty($lookup->deleted)) ? $lookup : null;
    }

    /**
     * The Account's ship-tos that are candidates at all: linked through the native Accounts `shipping_addresses` link, not deleted, not inactive.
     * @param SugarBean|null $account
     * @return SugarBean[]
     */
    public static function activeShipTosOfAccount($account): array
    {
        if (!$account || !$account->load_relationship('shipping_addresses')) {
            return array();
        }
        $link = $account->shipping_addresses ?? null;
        if (!is_object($link)) {
            return array();
        }

        $active = array();
        foreach ($link->getBeans() as $address) {
            if (!is_object($address) || !empty($address->deleted) || !empty($address->inactive)) {
                continue;
            }
            $active[] = $address;
        }

        return $active;
    }

    /**
     * The Ship To a new quote on this Account gets, or null for the seller to pick. (G223, G311, G748)
     * @param SugarBean|null $account
     * @return SugarBean|null
     */
    public static function defaultShipToOfAccount($account)
    {
        $active = array();
        $flagged = array();
        foreach (self::activeShipTosOfAccount($account) as $address) {
            $active[] = $address;
            if (!empty($address->erp_primary_ship_to)) {
                $flagged[] = $address;
            }
        }
        if (count($flagged) === 1) {
            return $flagged[0];
        }
        // (A lone active address that is flagged was answered just above.)
        if (count($active) === 1) {
            return $active[0];
        }

        return null;
    }
}
