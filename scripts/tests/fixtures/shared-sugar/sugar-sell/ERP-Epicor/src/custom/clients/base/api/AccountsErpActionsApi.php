<?php

/**
 * The Accounts header-button actions. (G392)
 *
 * Create Opportunity & Quote (`Accounts/{id}/erp-create-opp-quote`) is ERP-Core's ErpCreateOppQuoteApi; what Epicor
 * adds to it is its fragment of the erp_opp_quote_defaults extension (custom/Extension/application/Ext/ErpOppQuoteDefaults/).
 */
class AccountsErpActionsApi extends EpicorErpActionsApi
{
    private const SUPPORTED_ACTIONS = ['create_customer'];

    /** Account types a quote's price step creates in the ERP as themselves, as Send to Estimation does. */
    private const OWN_TYPE_ACCOUNT_TYPES = ['Prospect', 'Suspect'];

    /** G495 (🔒1759b) - what a seller reads when "Create Customer in Epicor" reaches an account Epicor already holds. */
    public const ALREADY_IN_ERP_MESSAGE = 'This account is already in Epicor, so it cannot be created there again. '
        . 'To make it a Customer, set Type to Customer and save: the change is sent to Epicor.';

    public function registerApiRest()
    {
        return array(
            'accountsErpAction' => array(
                'reqType' => 'POST',
                'path' => array('Accounts', '?', 'erp-action'),
                'pathVars' => array('module', 'record', ''),
                'method' => 'runErpAction',
                'shortHelp' => 'Runs an ERP write-back action for an account (Create ERP Account).',
                'exceptions' => array(
                    'SugarApiExceptionNotAuthorized',
                    'SugarApiExceptionInvalidParameter',
                    'SugarApiExceptionNotFound',
                ),
            ),
        );
    }

    public function runErpAction(ServiceBase $api, array $args): array
    {
        if (empty($args['record'])) {
            throw new SugarApiExceptionInvalidParameter('record id is required');
        }

        $action = $args['action'] ?? '';
        if (!in_array($action, self::SUPPORTED_ACTIONS, true)) {
            throw new SugarApiExceptionInvalidParameter('Unsupported action: ' . $action);
        }

        $bean = BeanFactory::retrieveBean('Accounts', $args['record']);
        if ($bean === null || $bean === false) {
            throw new SugarApiExceptionNotFound('Account not found');
        }

        if (!$bean->ACLAccess('edit')) {
            throw new SugarApiExceptionNotAuthorized('No edit access to this account');
        }

        // G495 (🔒1759b) - an account epicor already holds is refused, first. (decision 133)
        if (trim((string) ($bean->erp_sync_key ?? '')) !== '') {
            return array(
                'status' => 'error',
                'error' => 'Account is already linked to an ERP customer.',
                'message' => self::ALREADY_IN_ERP_MESSAGE,
                'record' => $bean->id,
                'erp_id' => $bean->erp_account_id ?? '',
            );
        }

        // Mirrors create-erp-account.js's own flow - the click switches the account to Customer and saves before calling here.
        // A quote's price step instead creates a Prospect or Suspect as its own type, asking for that with as_own_type.
        $ownType = !empty($args['as_own_type'])
            && in_array((string) ($bean->account_type ?? ''), self::OWN_TYPE_ACCOUNT_TYPES, true);
        if (($bean->account_type ?? '') !== 'Customer' && !$ownType) {
            return array(
                'status' => 'error',
                'message' => 'Only Customer accounts can be provisioned in ERP.',
                'record' => $bean->id,
            );
        }

        $cfg = $this->loadOrchestratorConfig();

        if ($cfg['url'] === '' || $cfg['token'] === '' || $cfg['tenant'] === '') {
            $GLOBALS['log']->error('Accounts ERP action: Missing orchestrator configuration', array(
                'orchestrator_url_empty' => ($cfg['url'] === ''),
                'api_token_empty' => ($cfg['token'] === ''),
                'tenant_id_empty' => ($cfg['tenant'] === ''),
            ));

            return array(
                'status' => 'error',
                'message' => 'ERP integration not configured. Contact administrator.',
                'record' => $bean->id,
            );
        }

        $result = $this->provisionAccount($bean, $cfg, $ownType ? 'prospect' : 'customer');

        // The connector stamps erp_sync_key/erp_account_id/erp_writeback_* directly on this same Account via its own Sugar Integrate call on success.
        $bean->retrieve($bean->id);

        if ($result['status'] === 'error') {
            // A refused create changes nothing: the type goes back to what the click replaced, never to a fixed one.
            $changed = false;
            $before = self::typeBeforeTheClick($args);
            if ($before !== null && $before !== (string) ($bean->account_type ?? '')) {
                $bean->account_type = $before;
                $changed = true;
            }
            if (!empty($result['error'])) {
                $bean->erp_writeback_status = $result['status'];
                // The seller-safe sentence, as the quote's panel gets; the raw diagnostic is already in the log.
                $bean->erp_writeback_msg = (string) ($result['message'] ?? $result['error']);
                $bean->erp_writeback_at = TimeDate::getInstance()->nowDb();
                $changed = true;
            }
            if ($changed) {
                $bean->save();
            }
        }

        return array(
            'status' => $result['status'],
            'message' => $result['message'],
            'record' => $bean->id,
            'erp_id' => $result['erp_id'] ?? '',
        );
    }

    /** The stored type the click switched to Customer, as the browser names it; null when absent or not a dropdown value. */
    private static function typeBeforeTheClick(array $args): ?string
    {
        $before = $args['account_type_before'] ?? null;
        if (!is_string($before)) {
            return null;
        }
        if ($before === '' || array_key_exists($before, self::appListStrings('account_type_dom'))) {
            return $before;
        }

        return null;
    }

    private static function appListStrings(string $dom): array
    {
        $strings = $GLOBALS['app_list_strings'] ?? null;
        if (!is_array($strings) || !isset($strings[$dom])) {
            $strings = return_app_list_strings_language($GLOBALS['current_language'] ?? 'en_us');
        }
        $list = is_array($strings) ? ($strings[$dom] ?? array()) : array();

        return is_array($list) ? $list : array();
    }
}
