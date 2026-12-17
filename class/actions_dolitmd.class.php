<?php
/* Copyright (C) 2023-2026 EVARISK <technique@evarisk.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/actions_dolitmd.class.php
 * \ingroup dolitmd
 * \brief   DoliTMD hook overload
 */

// Load Dolibarr libraries
require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';

// Load DoliTMD libraries
require_once __DIR__ . '/../lib/dolitmd.lib.php';

/**
 * Class ActionsDolitmd
 */
class ActionsDolitmd
{
    /**
     * @var DoliDB Database handler
     */
    public DoliDB $db;

    /**
     * @var string Error code (or message)
     */
    public string $error = '';

    /**
     * @var array Errors
     */
    public array $errors = [];

    /**
     * @var string[] Warnings, shown to the user by the hook manager (reset by it before each hook)
     */
    public $warnings = [];

    /**
     * @var array Hook results. Propagated to $hookmanager->resArray for later reuse (reset to null by the hook manager)
     */
    public $results = [];

    /**
     * @var string|null String displayed by executeHook() immediately after return (reset to null by the hook manager)
     */
    public $resprints = '';

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db)
    {
        $this->db = $db;
    }

    /**
     * The TMD requests in the objects known by Saturne: the generic list serves them
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function saturneExtendGetObjectsMetadata(array $parameters): int
    {
        $this->results = [];
        if (!isModEnabled('dolitmd')) {
            return 0;
        }

        $this->results['tmd'] = [
            'mainmenu'       => 'dolitmd',
            'leftmenu'       => 'tmd',
            'langs'          => 'Tmd',
            'langfile'       => 'dolitmd@dolitmd',
            'picto'          => 'fontawesome_fa-truck-moving_fas_#E67E22',
            'color'          => '#E67E22',
            'class_name'     => 'Tmd',
            'name_field'     => 'ref',
            'label_field'    => 'label',
            'post_name'      => 'fk_tmd',
            'link_name'      => 'dolitmd_tmd',
            'tab_type'       => 'tmd',
            'table_element'  => 'dolitmd_tmd',
            'hook_name_card' => 'tmdcard',
            'hook_name_list' => 'tmdlist',
            'create_url'     => 'dolitmd/view/tmd/tmd_card.php',
            'list_url'       => 'saturne/view/saturne_list.php?object_type=tmd',
            'defaultsort'    => 't.date_mail',
            'defaultorder'   => 'DESC',
            'class_path'     => 'dolitmd/class/tmd.class.php',
        ];

        return 0;
    }

    /**
     * The class of a TMD request, for the core functions that load an object by its element (inline edit of the list)
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function getElementProperties(array $parameters): int
    {
        $this->results = [];
        if (($parameters['elementType'] ?? '') === 'tmd' || ($parameters['elementType'] ?? '') === 'tmd@dolitmd') {
            $this->results = [
                'module'        => 'dolitmd',
                'element'       => 'tmd',
                'table_element' => 'dolitmd_tmd',
                'subelement'    => 'tmd',
                'classpath'     => 'dolitmd/class',
                'classfile'     => 'tmd',
                'classname'     => 'Tmd',
            ];
        }

        return 0;
    }

    /**
     * Script and style of the module on the list of the TMD requests (the generic list of Saturne loads only its own)
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function addHtmlHeader(array $parameters): int
    {
        $this->resprints = '';
        if (strpos($parameters['context'] ?? '', 'tmdlist_saturne') === false) {
            return 0;
        }

        $this->resprints = dolitmd_assets_html();

        return 0;
    }

    /**
     * Above the list of the TMD requests: the counters of the states and of the invoicing, each one a filter (clicked
     * again, it is removed), with the amounts of the invoicing; the menus of the period of reception and of the person.
     * The counters follow the period, the person and the category chosen
     *
     * @param  array        $parameters Hook metadata (context, etc...)
     * @param  CommonObject $object     Current object
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function saturneListTopBanner(array $parameters, $object): int
    {
        global $langs;

        $this->resprints = '';
        if (!is_object($object) || $object->element !== 'tmd') {
            return 0;
        }

        $context = dolitmd_list_context();
        $figures = $object->bannerFigures($context);
        $counts  = $figures['counts'];

        // The menu of DoliTMD stays on the left whatever page the user came from. The category chosen in the list (ADR
        // only, say) and the person stay through every filter of the banner
        $listUrl = dol_buildpath('/saturne/view/saturne_list.php', 1) . '?object_type=tmd&mainmenu=dolitmd&leftmenu=tmd';
        $listUrl .= $context['category'] !== null ? '&search_category=' . urlencode($context['category']) : '';
        $personParams = $context['person'] > 0 ? '&search_tmd_user=' . $context['person'] : '';
        $selected     = GETPOST('search_status', 'array');
        $selected     = is_array($selected) ? array_values(array_map('intval', $selected)) : [];
        $invoiced     = GETPOST('search_invoiced', 'array');
        $invoiced     = is_array($invoiced) ? array_values(array_map('intval', $invoiced)) : [];
        sort($invoiced);
        $subcontracted = GETPOST('search_subcontracted', 'alpha');
        $lateActive    = GETPOST('search_done', 'alpha') === '0' && GETPOSTISSET('search_date_due_dtendday');
        // The period of reception chosen (this month, say, or the dates typed in the filter of the column) stays through
        // the counters, and the counters through the periods
        $periodParams = dolitmd_date_range_params('date_mail', $context['range']['start'], $context['range']['end']);
        $followParams = implode('', array_map(static fn (int $state): string => '&search_invoiced[]=' . $state, $invoiced)) . (in_array($subcontracted, ['0', '1'], true) ? '&search_subcontracted=' . $subcontracted : '');
        // Late: not done, deadline yesterday at the latest (the filters of the list: follow-up and deadline), never a
        // subcontracted or erroneous one (the state pending)
        $yesterday   = dol_time_plus_duree(dol_now(), -1, 'd');
        $lateParams  = '&search_done=0&search_status[]=' . Tmd::STATUS_PENDING . '&search_subcontracted=0&search_date_due_dtendday=' . dol_print_date($yesterday, '%d') . '&search_date_due_dtendmonth=' . dol_print_date($yesterday, '%m') . '&search_date_due_dtendyear=' . dol_print_date($yesterday, '%Y');
        $stateParams = $lateActive ? $lateParams : implode('', array_map(static fn (int $status): string => '&search_status[]=' . $status, $selected));

        // Processing: all, late, then each state. Clicked again, a state goes back to all
        $stateUrl   = $listUrl . $periodParams . $personParams . $followParams;
        $allUrl     = $stateUrl . ($context['category'] !== null || $periodParams !== '' || $personParams !== '' || $followParams !== '' ? '' : '&button_removefilter=1');
        $processing = [[
            'id'     => 'all',
            'label'  => $langs->transnoentities('TmdAll'),
            'url'    => $allUrl,
            'active' => empty($selected) && !$lateActive,
        ], [
            'id'     => 'late',
            'label'  => $langs->transnoentities('TmdLate'),
            'url'    => $lateActive ? $allUrl : $listUrl . $periodParams . $personParams . $lateParams,
            'active' => $lateActive,
            'alert'  => true,
            'icon'   => 'fas fa-exclamation-triangle',
        ]];
        $states = ['pending' => [Tmd::STATUS_PENDING, 'TmdStatusPending'], 'done' => [Tmd::STATUS_DONE, 'TmdStatusDone'], 'erroneous' => [Tmd::STATUS_ERRONEOUS, 'TmdErroneousPlural']];
        foreach ($states as $id => $state) {
            $active       = $selected === [$state[0]] && !$lateActive;
            $processing[] = [
                'id'     => $id,
                'label'  => $langs->transnoentities($state[1]),
                'url'    => $active ? $allUrl : $stateUrl . '&search_status[]=' . $state[0],
                'active' => $active,
            ];
        }

        // Invoicing: subcontracted, then the invoicing read on the invoices, with their amount excluding tax. To invoice:
        // done, the invoice not issued yet. Clicked again, a filter is removed
        $followUrl = $listUrl . $periodParams . $personParams . ($lateActive ? '' : $stateParams);
        $toInvoice = [Tmd::INVOICE_NONE, Tmd::INVOICE_DRAFT];
        $toInvoiceActive = $invoiced === $toInvoice && $selected === [Tmd::STATUS_DONE] && $subcontracted === '';
        $invoicing = [[
            'id'     => 'subcontracted',
            'label'  => $langs->transnoentities('TmdSubcontractedPlural'),
            'url'    => $followUrl . ($subcontracted === '1' && empty($invoiced) ? '' : '&search_subcontracted=1'),
            'active' => $subcontracted === '1' && empty($invoiced),
            'amount' => dolitmd_amount_excl_tax($figures['amounts']['subcontracted']),
            'help'   => $langs->transnoentities('TmdSubcontractedAmountHelp'),
        ], [
            'id'     => 'toInvoice',
            'label'  => $langs->transnoentities('TmdToInvoice'),
            'url'    => $toInvoiceActive ? $listUrl . $periodParams . $personParams : $listUrl . $periodParams . $personParams . '&search_status[]=' . Tmd::STATUS_DONE . '&search_invoiced[]=' . Tmd::INVOICE_NONE . '&search_invoiced[]=' . Tmd::INVOICE_DRAFT,
            'active' => $toInvoiceActive,
            'amount' => dolitmd_amount_excl_tax($figures['amounts']['toInvoice']),
            'help'   => $langs->transnoentities('TmdToInvoiceAmountHelp'),
        ]];
        $invoiceStates = [
            'draft'    => [[Tmd::INVOICE_DRAFT], 'TmdDraftPlural'],
            'invoiced' => [[Tmd::INVOICE_ISSUED, Tmd::INVOICE_LEGACY], 'TmdInvoicedPlural'],
            'paid'     => [[Tmd::INVOICE_PAID], 'TmdPaidPlural'],
        ];
        foreach ($invoiceStates as $id => $state) {
            $active      = $invoiced === $state[0] && $subcontracted === '';
            $invoicing[] = [
                'id'     => $id,
                'label'  => $langs->transnoentities($state[1]),
                'url'    => $followUrl . ($active ? '' : implode('', array_map(static fn (int $invoice): string => '&search_invoiced[]=' . $invoice, $state[0]))),
                'active' => $active,
                'amount' => dolitmd_amount_excl_tax($figures['amounts'][$id]),
                'help'   => $langs->transnoentities('TmdInvoiceAmountHelp'),
            ];
        }
        $withValues = static fn (array $counters): array => array_map(static fn (array $counter): array => $counter + ['value' => $counts[$counter['id']]], $counters);

        // Menus: the period of reception (the dates typed in the filter of the column, when they are no period of the
        // menu), its picto on the choice shown; the person, with the photo of each user
        $range   = $context['range'];
        $periods = [['value' => '', 'label' => $langs->transnoentities('TmdPeriodAll'), 'url' => $listUrl . $personParams . $stateParams . $followParams, 'selected' => $range['start'] === null && $range['end'] === null]];
        foreach (dolitmd_list_periods() as $key => $period) {
            $periods[] = [
                'value'    => $key,
                'label'    => $langs->transnoentities($period['label']),
                'url'      => $listUrl . $personParams . $stateParams . $followParams . dolitmd_date_range_params('date_mail', $period['start'], $period['end']),
                'selected' => $range['start'] === $period['start'] && $range['end'] === $period['end'],
            ];
        }
        if (!in_array(true, array_column($periods, 'selected'), true)) {
            $periods[] = ['value' => 'custom', 'label' => $langs->transnoentities('TmdPeriodCustom'), 'url' => $listUrl . $personParams . $stateParams . $followParams . $periodParams, 'selected' => true];
        }
        foreach ($periods as $key => $period) {
            $periods[$key]['html']       = dolitmd_menu_option_html('', $period['label']);
            $periods[$key]['selectHtml'] = dolitmd_menu_option_html('far fa-calendar-alt', $period['label']);
        }
        $everyone = dolitmd_person_option_html(null, $langs->transnoentities('TmdPersonAll'));
        $persons  = [['value' => 0, 'label' => $langs->transnoentities('TmdPersonAll'), 'url' => $listUrl . $periodParams . $stateParams . $followParams, 'selected' => $context['person'] === 0, 'html' => $everyone, 'selectHtml' => $everyone]];
        foreach ($object->persons() as $userId => $person) {
            $html      = dolitmd_person_option_html($person);
            $persons[] = ['value' => $userId, 'label' => $person->getFullName($langs), 'url' => $listUrl . $periodParams . $stateParams . $followParams . '&search_tmd_user=' . $userId, 'selected' => $context['person'] === $userId, 'html' => $html, 'selectHtml' => $html];
        }

        $bannerBlocks  = [
            ['title' => $langs->transnoentities('TmdBannerProcessing'), 'counters' => $withValues($processing)],
            ['title' => $langs->transnoentities('TmdBannerInvoicing'), 'counters' => $withValues($invoicing)],
        ];
        $bannerMenus   = [
            ['id' => 'dolitmd-menu-period', 'label' => $langs->transnoentities('TmdPeriodReceived'), 'help' => $langs->transnoentities('TmdPeriodHelp'), 'name' => '', 'set' => $periodParams !== '', 'options' => $periods],
            ['id' => 'dolitmd-menu-person', 'label' => $langs->transnoentities('TmdPerson'), 'help' => $langs->transnoentities('TmdPersonHelp'), 'name' => 'search_tmd_user', 'set' => $context['person'] > 0, 'options' => $persons],
        ];
        $bannerContext = $context['query'];

        ob_start();
        include __DIR__ . '/../core/tpl/dolitmd_tmd_list_banner.tpl.php';
        $this->resprints = ob_get_clean();

        return 0;
    }

    /**
     * The person chosen above the list of the TMD requests: who did the request, else the one its ticket is assigned to
     *
     * @param  array        $parameters Hook metadata (context, etc...)
     * @param  CommonObject $object     Current object
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function printFieldListWhere(array $parameters, $object): int
    {
        $this->resprints = '';
        if (is_object($object) && $object->element === 'tmd') {
            $this->resprints = $object->personSql(dolitmd_list_person());
        }

        return 0;
    }

    /**
     * The person chosen above the list of the TMD requests, kept by its sorting and its pages
     *
     * @param  array        $parameters Hook metadata (context, etc...)
     * @param  CommonObject $object     Current object
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function printFieldListSearchParam(array $parameters, $object): int
    {
        $this->resprints = '';
        $person          = dolitmd_list_person();
        if (is_object($object) && $object->element === 'tmd' && $person > 0) {
            $this->resprints = '&search_tmd_user=' . $person;
        }

        return 0;
    }

    /**
     * Mass actions of the list of the TMD requests: the states (invoiced first), the deletion and the export. Replaces the
     * standard ones: archiving would write a state the requests do not have
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function addMoreMassActions(array $parameters): int
    {
        global $langs, $listXlsxExportAvailable, $permissiontodelete, $user;

        $this->resprints = '';
        if (strpos($parameters['context'] ?? '', 'tmdlist_saturne') === false) {
            return 0;
        }

        $langs->load('dolitmd@dolitmd');
        $actions = ['0' => '-- ' . $langs->trans('SelectAction') . ' --'];
        if ($user->hasRight('dolitmd', 'tmd', 'write') && isModEnabled('invoice') && $user->hasRight('facture', 'creer')) {
            $actions['tmdinvoice'] = '<span class="fas fa-file-invoice paddingrightonly"></span>' . $langs->trans('TmdMassCreateInvoices');
        }
        if ($user->hasRight('dolitmd', 'tmd', 'write')) {
            foreach (dolitmd_mass_states() + dolitmd_mass_flags() as $code => $state) {
                $actions[$code] = '<span class="fas ' . $state['icon'] . ' paddingrightonly"></span>' . $langs->trans($state['label']);
            }
            // Requests that are one (a mail sent twice, an answer that made a request): merged into one of them
            $actions['tmdmerge'] = '<span class="fas fa-object-group paddingrightonly"></span>' . $langs->trans('TmdMassMerge');
        }
        if (!empty($listXlsxExportAvailable)) {
            $actions['export_xlsx'] = '<span class="fas fa-file-excel paddingrightonly"></span>' . $langs->trans('XlsxExportSelection');
        }
        if (!empty($permissiontodelete)) {
            $actions['predelete'] = img_picto('', 'delete', 'class="pictofixedwidth"') . $langs->trans('Delete');
        }
        foreach ($actions as $code => $label) {
            $this->resprints .= '<option value="' . dol_escape_htmltag($code) . '"' . ($code === '0' ? '' : ' data-html="' . dol_escape_htmltag($label) . '"') . '>' . $label . '</option>';
        }

        return 1;
    }

    /**
     * Confirmation of a mass change of state, of the invoices, of a merge (the request kept chosen among the ones
     * checked, the oldest one first)
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function doPreMassActions(array $parameters): int
    {
        global $db, $langs, $massaction;

        $this->resprints = '';
        $states          = dolitmd_mass_states();
        // The mass action of the page: emptied by the list once confirmed (the select still posts it)
        $massaction      = (string) $massaction;
        $flags           = dolitmd_mass_flags();
        if (strpos($parameters['context'] ?? '', 'tmdlist_saturne') === false || (!isset($states[$massaction]) && !isset($flags[$massaction]) && !in_array($massaction, ['tmdinvoice', 'tmdmerge'], true))) {
            return 0;
        }

        $langs->load('dolitmd@dolitmd');
        $toselect = (array) ($parameters['toselect'] ?? GETPOST('toselect', 'array'));
        $form     = new Form($db);

        if ($massaction === 'tmdinvoice') {
            $this->resprints = $form->formconfirm($_SERVER['PHP_SELF'], $langs->trans('TmdMassCreateInvoices'), $langs->trans('TmdMassCreateInvoicesQuestion', count($toselect)), 'tmd_create_invoices', [], 'yes', 0, 200, 500, 1);
            return 0;
        }
        if ($massaction === 'tmdmerge') {
            require_once __DIR__ . '/tmdmerger.class.php';
            $requests = (new TmdMerger($db))->requestLabels(array_map('intval', $toselect));
            if (count($requests) < 2) {
                setEventMessages($langs->trans('TmdMergeNeedTwo'), null, 'warnings');
                return 0;
            }
            $question = [['type' => 'select', 'name' => 'tmd_merge_keep', 'label' => $langs->trans('TmdMergeKeep'), 'values' => $requests, 'default' => (string) array_key_first($requests), 'select_show_empty' => 0, 'morecss' => 'minwidth400 maxwidth500 widthcentpercentminusx']];
            $this->resprints = $form->formconfirm($_SERVER['PHP_SELF'], $langs->trans('TmdMassMerge'), $langs->trans('TmdMassMergeQuestion', count($requests)), 'tmd_merge', $question, 'yes', 0, 250, 700, 1);
            return 0;
        }

        if (isset($flags[$massaction])) {
            $question        = [['type' => 'hidden', 'name' => 'tmd_flag_value', 'value' => $flags[$massaction]['value']]];
            $this->resprints = $form->formconfirm($_SERVER['PHP_SELF'], $langs->trans($flags[$massaction]['label']), $langs->trans($flags[$massaction]['question'], count($toselect)), 'tmd_set_subcontracted', $question, 'yes', 0, 200, 500, 1);
            return 0;
        }

        $question = [['type' => 'hidden', 'name' => 'tmd_state', 'value' => $states[$massaction]['state']]];

        $this->resprints = $form->formconfirm($_SERVER['PHP_SELF'], $langs->trans($states[$massaction]['label']), $langs->trans('TmdMassStateQuestion', count($toselect), $langs->transnoentities($states[$massaction]['stateLabel'])), 'tmd_set_state', $question, 'yes', 0, 200, 500, 1);

        return 0;
    }

    /**
     * Mass change of state, once confirmed: each request checked takes the state (its ticket follows). On the card of
     * the ticket of a request: the sender and the reply-to address of its messages
     *
     * @param  array        $parameters Hook metadata (context, etc...)
     * @param  CommonObject $object     Current object
     * @param  string       $action     Current action
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function doActions(array $parameters, $object, $action): int
    {
        global $langs, $user;

        if (is_object($object) && $object->element === 'ticket') {
            $this->setTicketMailAddresses($object);
            return 0;
        }
        // The list reads the invoicing of the requests on their invoices first (an invoice changed without trigger)
        if (is_object($object) && $object->element === 'tmd' && strpos($parameters['context'] ?? '', 'tmdlist_saturne') !== false && isModEnabled('invoice')) {
            Tmd::refreshInvoiceStates($this->db);
        }
        if (!is_object($object) || $object->element !== 'tmd' || !in_array($action, ['tmd_set_state', 'tmd_set_subcontracted', 'tmd_create_invoices', 'tmd_merge'], true) || GETPOST('confirm', 'alpha') !== 'yes') {
            return 0;
        }
        if (!$user->hasRight('dolitmd', 'tmd', 'write')) {
            setEventMessages($langs->trans('NotEnoughPermissions'), [], 'errors');
            return 0;
        }

        $langs->load('dolitmd@dolitmd');

        if ($action === 'tmd_create_invoices') {
            return $this->createInvoices();
        }
        if ($action === 'tmd_merge') {
            return $this->mergeRequests();
        }
        if ($action === 'tmd_set_subcontracted') {
            return $this->setSubcontracted(GETPOSTINT('tmd_flag_value') ? 1 : 0);
        }
        $state   = GETPOSTINT('tmd_state');
        $changed = 0;
        $errors  = [];
        // The closing of the tickets runs their triggers: a warning they print would land above the page
        ob_start();
        foreach (array_map('intval', (array) GETPOST('toselect', 'array')) as $id) {
            $tmd = new Tmd($this->db);
            if ($id <= 0 || $tmd->fetch($id) <= 0 || (int) $tmd->status === Tmd::STATUS_DELETED) {
                continue;
            }
            // Already in this state, ticks included
            if ($tmd->hasState($state)) {
                continue;
            }
            if ($tmd->setState($user, $state) > 0) {
                $changed++;
            } else {
                $errors[] = $tmd->ref . ' : ' . $tmd->error;
            }
        }
        $printed = ob_get_clean();
        if (trim((string) $printed) !== '') {
            dol_syslog(__METHOD__ . ' output dropped: ' . dol_trunc(strip_tags((string) $printed), 500), LOG_WARNING);
        }

        if ($changed > 0) {
            setEventMessages($langs->trans('TmdMassStateDone', $changed, $langs->transnoentities((string) (Tmd::STATE_LABELS[$state] ?? ''))), []);
        }
        if ($errors) {
            setEventMessages($langs->trans('TmdFlagError'), $errors, 'errors');
        }

        return 0;
    }

    /**
     * Ticket of a TMD request (card of the ticket): the messages written from it give the TMD mailbox as reply-to
     * address, instead of the one of the module Ticket (the same for every ticket). The answers of the customer come
     * back to that mailbox, where DoliTMD adds them to the ticket (its Message-ID). They come from the sender chosen in
     * the setup of DoliTMD, else from the one of the module Ticket: the mail leaves by the mail server of Dolibarr
     *
     * @param  CommonObject $ticket Ticket of the card
     * @return void
     */
    protected function setTicketMailAddresses($ticket): void
    {
        global $conf;

        require_once __DIR__ . '/tmdmailhandler.class.php';

        if (empty($ticket->id) || !isModEnabled('dolitmd')) {
            return;
        }
        $mailbox = TmdMailHandler::configuredMailbox($this->db);
        $replyTo = $mailbox !== null && isValidEmail((string) $mailbox->email) ? (string) $mailbox->email : '';
        $sender  = strtolower(trim(getDolGlobalString('DOLITMD_MAIL_FROM')));
        if ($replyTo === '' && $sender === '') {
            return;
        }
        $request = $this->db->getRow('SELECT rowid FROM ' . $this->db->prefix() . 'dolitmd_tmd WHERE fk_ticket = ' . ((int) $ticket->id) . ' AND entity IN (' . getEntity('tmd') . ') AND status >= 0');
        if (!is_object($request)) {
            return;
        }
        // For this page only: never saved
        if ($replyTo !== '') {
            $conf->global->TICKET_NOTIFICATION_EMAIL_REPLYTO = $replyTo;
        }
        if ($sender !== '') {
            $conf->global->TICKET_NOTIFICATION_EMAIL_FROM = $sender;
        }
    }

    /**
     * Requests checked subcontracted or not any more, once confirmed: a request subcontracted now becomes done (its
     * ticket closes); not any more, its state stays as it is. Their invoice stays as it is
     *
     * @param  int $value 1 subcontracted, 0 not any more
     * @return int        0
     */
    protected function setSubcontracted(int $value): int
    {
        global $langs, $user;

        $changed = 0;
        $errors  = [];
        // The closing of the tickets runs their triggers: a warning they print would land above the page
        ob_start();
        foreach (array_map('intval', (array) GETPOST('toselect', 'array')) as $id) {
            $tmd = new Tmd($this->db);
            if ($id <= 0 || $tmd->fetch($id) <= 0 || (int) $tmd->status === Tmd::STATUS_DELETED || (int) $tmd->subcontracted === $value) {
                continue;
            }
            if ($tmd->setFlag($user, 'subcontracted', $value) > 0) {
                $changed++;
            } else {
                $errors[] = $tmd->ref . ' : ' . $tmd->error;
            }
        }
        $printed = ob_get_clean();
        if (trim((string) $printed) !== '') {
            dol_syslog(__METHOD__ . ' output dropped: ' . dol_trunc(strip_tags((string) $printed), 500), LOG_WARNING);
        }

        if ($changed > 0) {
            setEventMessages($langs->trans($value ? 'TmdMassSubcontractedDone' : 'TmdMassNotSubcontractedDone', $changed), []);
        }
        if ($errors) {
            setEventMessages($langs->trans('TmdFlagError'), $errors, 'errors');
        }

        return 0;
    }

    /**
     * Requests checked merged into the one chosen, once confirmed (TmdMerger::merge(), one after the other)
     *
     * @return int 0
     */
    protected function mergeRequests(): int
    {
        global $langs, $user;

        require_once __DIR__ . '/tmdmerger.class.php';

        $ids    = array_values(array_unique(array_filter(array_map('intval', (array) GETPOST('toselect', 'array')))));
        $keepId = GETPOSTINT('tmd_merge_keep');
        $target = new Tmd($this->db);
        if (count($ids) < 2 || !in_array($keepId, $ids, true) || $target->fetch($keepId) <= 0 || (int) $target->status < 0) {
            setEventMessages($langs->trans('TmdMergeNeedTwo'), [], 'errors');
            return 0;
        }

        $merger = new TmdMerger($this->db);
        $merged = [];
        $errors = [];
        // Tickets cancelled, contacts added: a warning their triggers print would land above the page
        ob_start();
        foreach (array_diff($ids, [$keepId]) as $id) {
            $source = new Tmd($this->db);
            if ($source->fetch($id) <= 0 || (int) $source->status < 0) {
                continue;
            }
            // The request kept read again: the merge before changed it (answers, fields taken)
            $target->fetch($keepId);
            if ($merger->merge($target, $source, $user) > 0) {
                $merged[] = $source->ref;
            } else {
                $errors[] = $source->ref . ' : ' . $merger->error;
            }
        }
        $printed = ob_get_clean();
        if (trim((string) $printed) !== '') {
            dol_syslog(__METHOD__ . ' output dropped: ' . dol_trunc(strip_tags((string) $printed), 500), LOG_WARNING);
        }

        if ($merged) {
            setEventMessages($langs->trans('TmdMassMergeDone', implode(', ', $merged), $target->getNomUrl(1)), []);
        }
        if ($errors) {
            setEventMessages($langs->trans('TmdMergeError'), $errors, 'errors');
        }

        return 0;
    }

    /**
     * Invoices of the requests checked, once confirmed: one draft invoice per thirdparty
     *
     * @return int 0
     */
    protected function createInvoices(): int
    {
        global $langs, $user;

        require_once __DIR__ . '/tmdinvoicer.class.php';

        $invoicer = new TmdInvoicer($this->db);
        // The closing of the tickets runs their triggers: a warning they print would land above the page
        ob_start();
        $made    = $invoicer->createInvoices($user, array_map('intval', (array) GETPOST('toselect', 'array')));
        $printed = ob_get_clean();
        if (trim((string) $printed) !== '') {
            dol_syslog(__METHOD__ . ' output dropped: ' . dol_trunc(strip_tags((string) $printed), 500), LOG_WARNING);
        }

        if ($made > 0) {
            setEventMessages($langs->trans('TmdMassInvoicesDone', $made), $invoicer->invoices);
        }
        if ($invoicer->skipped) {
            setEventMessages($langs->trans('TmdMassInvoicesSkipped'), $invoicer->skipped, 'warnings');
        }
        if ($invoicer->errors) {
            setEventMessages($langs->trans('TmdMassInvoicesError'), $invoicer->errors, 'errors');
        }

        return 0;
    }

    /**
     * Type of the templates of the automatic mails in Setup > Emails > Templates
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function emailElementlist(array $parameters): int
    {
        global $langs;

        $this->results = [];
        if (strpos($parameters['context'] ?? '', 'emailtemplates') !== false && isModEnabled('dolitmd')) {
            $langs->load('dolitmd@dolitmd');
            $this->results = ['dolitmd_tmd' => img_picto('', 'fontawesome_fa-truck-moving_fas_#E67E22', 'class="pictofixedwidth"') . dol_escape_htmltag($langs->trans('TmdRequests'))];
        }

        return 0;
    }

    /**
     * The ticks done and invoiced of the list, saved at once (js/modules/tmd.js)
     *
     * @param  array        $parameters Hook metadata (context, etc...)
     * @param  CommonObject $object     Current object
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function saturnePrintFieldListLoopObject(array $parameters, $object): int
    {
        global $user;

        global $langs;

        $this->results = [];
        if (!is_object($object) || $object->element !== 'tmd') {
            return 0;
        }

        $key = $parameters['key'] ?? '';
        if ($key === 'done') {
            // Column « Follow-up »: done and invoiced side by side
            $this->results[$key] = dolitmd_flags_html($object, $user->hasRight('dolitmd', 'tmd', 'write'));
        } elseif ($key === 'status') {
            $this->results[$key] = dolitmd_state_html($object, $user->hasRight('dolitmd', 'tmd', 'write'));
        } elseif ($key === 'date_due') {
            $this->results[$key] = dolitmd_due_html($object);
        } elseif ($key === 'label' && (int) $object->nb_replies > 0) {
            // Answers of the sender added to the ticket: a badge before the subject (cut when long)
            $title = $langs->transnoentities('TmdRepliesCount', (int) $object->nb_replies);
            if (!empty($object->date_last_reply)) {
                $title .= ' — ' . $langs->transnoentities('TmdDateLastReply') . ' : ' . dol_print_date($object->date_last_reply, 'dayhour', 'tzuserrel');
            }
            $this->results[$key] = '<span class="dolitmd-replies classfortooltip" title="' . dol_escape_htmltag($title) . '"><i class="fas fa-comment-dots"></i> ' . ((int) $object->nb_replies) . '</span> '
                . dol_escape_htmltag((string) $object->label);
        } elseif ($key === 'fk_soc' && empty($object->fk_soc) && !empty($object->email_from)) {
            // No thirdparty nor contact with the address of the sender: the address itself, so that the request is known,
            // and the button that creates its thirdparty
            $this->results[$key] = dolitmd_sender_html($object, dolitmd_can_create_thirdparty($user));
        } elseif ($key === 'fk_user_done' && (!empty($object->subcontracted) || (int) $object->fk_user_done > 0)) {
            // Column « Done by »: the photo alone, the name in its tooltip, so that the column stays narrow; the
            // subcontractor of a request subcontracted
            $this->results[$key] = dolitmd_done_by_html($object, true);
        } elseif ($key === 'invoiced') {
            // Column « Invoicing »: read on the invoice
            $this->results[$key] = dolitmd_invoice_state_html($object) . dolitmd_invoice_html($object);
        }

        return 0;
    }

    /**
     * Modal creating the thirdparty of an unknown sender, under the list of the TMD requests (out of the form of the list)
     *
     * @param  array $parameters Hook metadata (context, etc...)
     * @return int               0 < on error, 0 on success, 1 to replace standard code
     */
    public function printCommonFooter(array $parameters): int
    {
        global $conf, $db, $langs, $mysoc, $user;

        if (strpos($parameters['context'] ?? '', 'tmdlist_saturne') === false || !dolitmd_can_create_thirdparty($user)) {
            return 0;
        }

        $langs->load('dolitmd@dolitmd');
        include __DIR__ . '/../core/tpl/dolitmd_thirdparty_create_modal.tpl.php';

        return 0;
    }

    /**
     * Block « TMD » in the panel of a mail of Inbox: the request the mail is in, or the one of its thread (read by Inbox
     * at ajax/inbox.php after the panel is shown). Nothing for a mail about no request
     *
     * @param  array       $parameters  Hook metadata: mail, account, message_id, from, subject, mailref, socid, contactid
     * @param  object|null $object      Nothing
     * @param  string      $action      Nothing
     * @param  HookManager $hookmanager Hook manager: the blocks of the other modules are kept
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function inboxMailPanels(array $parameters, $object = null, $action = '', $hookmanager = null): int
    {
        global $langs, $user;

        $this->results = [];
        $row           = $this->inboxMail($parameters, 'read');
        if ($row === null) {
            return 0;
        }
        require_once __DIR__ . '/tmdinbox.class.php';
        if ((new TmdInbox($this->db))->relationOf($row)['id'] <= 0) {
            return 0;
        }

        $langs->load('dolitmd@dolitmd');
        $panels                  = is_object($hookmanager) && is_array($hookmanager->resArray['panels'] ?? null) ? $hookmanager->resArray['panels'] : [];
        $panels[]                = ['id' => 'dolitmd', 'title' => $langs->transnoentities('TmdInboxPanelTitle'), 'icon' => 'truck', 'url' => dol_buildpath('/dolitmd/ajax/inbox.php', 1) . '?mail=' . ((int) $row->rowid)];
        $this->results['panels'] = $panels;

        return 0;
    }

    /**
     * Button « Link to a TMD request » on a mail of Inbox about no request, for the users who may change the requests:
     * a window of Inbox to choose the request (view/tmd/tmd_inbox_link.php)
     *
     * @param  array       $parameters  Hook metadata: mail, account, message_id, from, subject, mailref, socid, contactid
     * @param  object|null $object      Nothing
     * @param  string      $action      Nothing
     * @param  HookManager $hookmanager Hook manager: the actions of the other modules are kept
     * @return int                      0 < on error, 0 on success, 1 to replace standard code
     */
    public function inboxMailActions(array $parameters, $object = null, $action = '', $hookmanager = null): int
    {
        global $langs;

        $this->results = [];
        $row           = $this->inboxMail($parameters, 'write');
        if ($row === null || trim((string) $row->message_id) === '') {
            return 0;
        }
        require_once __DIR__ . '/tmdinbox.class.php';
        if ((new TmdInbox($this->db))->relationOf($row)['id'] > 0) {
            return 0;
        }

        $langs->load('dolitmd@dolitmd');
        $actions                  = is_object($hookmanager) && is_array($hookmanager->resArray['actions'] ?? null) ? $hookmanager->resArray['actions'] : [];
        $actions[]                = ['label' => $langs->transnoentities('TmdInboxLinkToRequest'), 'icon' => 'truck', 'window' => true, 'url' => TmdInbox::linkUrl((int) $row->rowid)];
        $this->results['actions'] = $actions;

        return 0;
    }

    /**
     * PDF of an invoice made, whatever its model: when it invoices TMD requests, their detail per requester is made in
     * a PDF of its own next to it (annex « …-detail-dgd.pdf »). The PDF of the invoice is never touched; an annex not
     * made is a warning, the invoice is made all the same
     *
     * @param  array  $parameters Hook metadata: file, object (the invoice), outputlangs
     * @param  object $object     PDF model
     * @param  string $action     Action
     * @return int                0 < on error, 0 on success, 1 to replace standard code
     */
    public function afterPDFCreation(array $parameters, $object, $action): int
    {
        global $langs;

        $invoice = $parameters['object'] ?? null;
        if (!isModEnabled('dolitmd') || !($invoice instanceof Facture) || empty($parameters['file'])) {
            return 0;
        }
        require_once __DIR__ . '/tmdinvoiceannex.class.php';
        $annex = new TmdInvoiceAnnex($this->db);
        $annex->write($invoice,(string) $parameters['file'], ($parameters['outputlangs'] ?? null) instanceof Translate ? $parameters['outputlangs'] : $langs);
        $this->warnings = $annex->warnings;

        return 0;
    }

    /**
     * Mail of Inbox of a hook, when the user may read or change the TMD requests and reads its mailbox
     *
     * @param  array       $parameters Hook metadata (mail)
     * @param  string      $right      read or write
     * @return object|null             Row of llx_inbox_mail
     */
    protected function inboxMail(array $parameters, string $right): ?object
    {
        global $user;

        if (!isModEnabled('dolitmd') || empty($parameters['mail']) || !is_object($user) || !$user->hasRight('dolitmd', 'tmd', $right)) {
            return null;
        }
        require_once __DIR__ . '/tmdinbox.class.php';

        return (new TmdInbox($this->db))->mailRow((int) $parameters['mail'], $user);
    }
}
