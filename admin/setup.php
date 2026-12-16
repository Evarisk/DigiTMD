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
 * \file    admin/setup.php
 * \ingroup dolitmd
 * \brief   DoliTMD setup page: reception (mailbox, person assigned, sender of the mails), delay, invoicing, automatic mails
 */

// Load DoliTMD environment
if (file_exists('../dolitmd.main.inc.php')) {
    require_once __DIR__ . '/../dolitmd.main.inc.php';
} elseif (file_exists('../../dolitmd.main.inc.php')) {
    require_once __DIR__ . '/../../dolitmd.main.inc.php';
} else {
    die('Include of dolitmd main fails');
}

// Load Dolibarr libraries
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';

// Load DoliTMD libraries
require_once __DIR__ . '/../lib/dolitmd.lib.php';
require_once __DIR__ . '/../class/tmdmailer.class.php';
require_once __DIR__ . '/../class/tmdmailhandler.class.php';
require_once __DIR__ . '/../class/tmdinvoicer.class.php';
require_once __DIR__ . '/../class/tmdpublicrequest.class.php';

// Global variables definitions
global $conf, $db, $langs, $user;

// Load translation files required by the page
saturne_load_langs(['admin', 'bills', 'errors']);

// Get parameters
$action     = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

// Initialize view objects
$form = new Form($db);

// Security check - Protection if external user
$permissiontoread = $user->hasRight('dolitmd', 'adminpage', 'read');
saturne_check_access($permissiontoread);

$mailboxes = dolitmd_inbox_mailboxes();

/*
 * Actions
 */

if ($action == 'set_config' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $mailboxId = GETPOSTINT('mailbox');
    if ($mailboxId > 0 && !array_key_exists($mailboxId, $mailboxes)) {
        $mailboxId = 0;
    }
    // People the tickets are assigned to (the first one of the list is « Assigned to » of the ticket): active internal
    // users only
    $assignUserIds = [];
    foreach ((array) GETPOST('assign_user', 'array:int') as $assignUserId) {
        $assignUser = new User($db);
        if ((int) $assignUserId > 0 && $assignUser->fetch((int) $assignUserId) > 0 && empty($assignUser->socid) && !empty($assignUser->statut)) {
            $assignUserIds[] = (int) $assignUserId;
        }
    }
    $assignUserIds = array_values(array_unique($assignUserIds));
    $delay     = max(0, min(365, GETPOSTINT('delay_days')));
    $productId = GETPOSTINT('invoice_product');
    // Address(es) told of each new ticket, comma separated as the module Ticket takes them
    $notifyTo  = implode(', ', array_filter(array_map('trim', preg_split('/[,;]/', GETPOST('notify_email', 'alphanohtml')) ?: [])));
    foreach (array_filter(array_map('trim', explode(',', $notifyTo))) as $notifyEmail) {
        if (!isValidEmail($notifyEmail)) {
            setEventMessages($langs->trans('ErrorBadEMail', $notifyEmail), [], 'errors');
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        }
    }
    // Sender of the mails: one of the addresses offered, or the one already saved
    $mailFrom = strtolower(trim(GETPOST('mail_from', 'alphanohtml')));
    if ($mailFrom !== '' && !array_key_exists($mailFrom, TmdMailer::senderChoices($db)) && $mailFrom !== strtolower(getDolGlobalString(TmdMailer::SENDER_CONST))) {
        $mailFrom = '';
    }

    // A mailbox newly chosen: only the mails received from now on become requests, never its history
    if ($mailboxId > 0 && $mailboxId !== getDolGlobalInt('DOLITMD_INBOX_ACCOUNT')) {
        dolibarr_set_const($db, 'DOLITMD_INBOX_SINCE', (string) dol_now(), 'chaine', 0, '', $conf->entity);
    }
    dolibarr_set_const($db, 'DOLITMD_INBOX_ACCOUNT', $mailboxId > 0 ? (string) $mailboxId : '', 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'DOLITMD_TICKET_USER', implode(',', $assignUserIds), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'DOLITMD_TICKET_NOTIFICATION_EMAIL_TO', $notifyTo, 'chaine', 0, '', $conf->entity);
    if (GETPOSTISSET('mail_from')) {
        dolibarr_set_const($db, TmdMailer::SENDER_CONST, $mailFrom, 'chaine', 0, '', $conf->entity);
    }
    dolibarr_set_const($db, 'DOLITMD_DELAY_DAYS', (string) $delay, 'chaine', 0, '', $conf->entity);
    if (GETPOSTISSET('invoice_product')) {
        dolibarr_set_const($db, 'DOLITMD_INVOICE_PRODUCT', $productId > 0 ? (string) $productId : '', 'chaine', 0, '', $conf->entity);
    }
    // Invoices made: their project, the thirdparties invoiced per request (their purchase order on each invoice), one
    // line per requester
    if (GETPOSTISSET('invoice_project')) {
        $projectId = GETPOSTINT('invoice_project');
        dolibarr_set_const($db, 'DOLITMD_INVOICE_PROJECT', $projectId > 0 ? (string) $projectId : '', 'chaine', 0, '', $conf->entity);
    }
    if (GETPOSTISSET('invoice_settings')) {
        $perRequest = array_values(array_unique(array_filter(array_map('intval', (array) GETPOST('invoice_per_request', 'array:int')))));
        dolibarr_set_const($db, 'DOLITMD_INVOICE_PER_REQUEST_SOCIDS', implode(',', $perRequest), 'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLITMD_INVOICE_GROUP_BY_REQUESTER', GETPOSTINT('invoice_group_by_requester') ? '1' : '0', 'chaine', 0, '', $conf->entity);
    }

    setEventMessages($langs->trans('TmdSetupSaved'), []);
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

/*
 * View
 */

$title    = $langs->trans('ModuleSetup', 'DoliTMD');
$help_url = 'FR:Module_DoliTMD';

saturne_header(0, '', $title, $help_url);

// Subheader
$linkback = '<a href="' . dol_escape_htmltag($backtopage ?: DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1') . '">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($title, $linkback, 'title_setup');

// Configuration header
$head = dolitmd_admin_prepare_head();
print dol_get_fiche_head($head, 'settings', $title, -1, 'dolitmd_color@dolitmd');

$mailboxId = getDolGlobalInt('DOLITMD_INBOX_ACCOUNT');
if (!isModEnabled('inbox')) {
    print '<div class="warning">' . $langs->trans('TmdSetupInboxDisabled') . '</div>';
} elseif (empty($mailboxes)) {
    print '<div class="warning">' . $langs->trans('TmdSetupNoInboxMailbox') . '</div>';
} elseif ($mailboxId > 0) {
    $status = $db->getRow('SELECT status FROM ' . $db->prefix() . 'inbox_account WHERE rowid = ' . $mailboxId);
    if (!is_object($status) || (int) $status->status !== 1) {
        print '<div class="warning">' . $langs->trans('TmdSetupMailboxNotActive') . '</div>';
    }
}

print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="set_config">';

// Reception
print load_fiche_titre($langs->trans('TmdSetupReception'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>' . $langs->trans('Parameters') . '</td><td>' . $langs->trans('Description') . '</td><td>' . $langs->trans('Value') . '</td></tr>';

print '<tr class="oddeven"><td><label for="mailbox">' . $langs->trans('TmdSetupMailbox') . '</label></td>';
print '<td>' . $langs->trans('TmdSetupMailboxHelp') . '</td>';
print '<td>' . $form->selectarray('mailbox', $mailboxes, $mailboxId, $langs->transnoentities('TmdSetupNoMailbox'), 0, 0, '', 0, 0, isModEnabled('inbox') ? 0 : 1, '', 'minwidth300') . '</td>';
print '</tr>';

print '<tr class="oddeven"><td><label for="assign_user">' . $langs->trans('TmdSetupAssignUser') . '</label></td>';
print '<td>' . $langs->trans('TmdSetupAssignUserHelp') . '</td>';
print '<td>' . img_picto('', 'user', 'class="pictofixedwidth"') . $form->select_dolusers(TmdMailHandler::assignUserIds($db), 'assign_user', 0, null, 0, '', '', (string) $conf->entity, 0, 0, '', 0, '', 'minwidth300 maxwidth400 widthcentpercentminusx', 1, 0, true) . '</td>';
print '</tr>';

// The address of the module Ticket stays the one of the other tickets: shown, so that the choice is made knowingly
$globalNotifyTo = getDolGlobalString('TICKET_NOTIFICATION_EMAIL_TO');
print '<tr class="oddeven"><td><label for="notify_email">' . $langs->trans('TmdSetupNotifyEmail') . '</label></td>';
print '<td>' . $langs->trans('TmdSetupNotifyEmailHelp', $globalNotifyTo !== '' ? $globalNotifyTo : $langs->transnoentities('TmdSetupNotifyEmailNone')) . '</td>';
print '<td>' . img_picto('', 'email', 'class="pictofixedwidth"') . '<input type="text" class="minwidth300 maxwidth400 widthcentpercentminusx" id="notify_email" name="notify_email" value="' . dol_escape_htmltag(getDolGlobalString('DOLITMD_TICKET_NOTIFICATION_EMAIL_TO')) . '" placeholder="' . dol_escape_htmltag($globalNotifyTo) . '"></td>';
print '</tr>';

// Sender of every mail of DoliTMD; an address saved that is no longer offered stays shown, so as not to be lost silently
$mailFromChoices = TmdMailer::senderChoices($db);
$mailFrom        = strtolower(getDolGlobalString(TmdMailer::SENDER_CONST));
if ($mailFrom !== '' && !array_key_exists($mailFrom, $mailFromChoices)) {
    $mailFromChoices = [$mailFrom => $mailFrom] + $mailFromChoices;
}
print '<tr class="oddeven"><td><label for="mail_from">' . $langs->trans('TmdSetupMailFrom') . '</label></td>';
print '<td>' . $langs->trans('TmdSetupMailFromHelp') . '</td>';
print '<td>' . $form->selectarray('mail_from', $mailFromChoices, $mailFrom, $langs->transnoentities('TmdSetupMailFromDefault'), 0, 0, '', 0, 0, 0, '', 'minwidth300') . '</td>';
print '</tr>';
print '</table>';

// Delay
print load_fiche_titre($langs->trans('TmdSetupDelay'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>' . $langs->trans('Parameters') . '</td><td>' . $langs->trans('Description') . '</td><td>' . $langs->trans('Value') . '</td></tr>';
print '<tr class="oddeven"><td><label for="delay_days">' . $langs->trans('TmdSetupDelayDays') . '</label></td>';
print '<td>' . $langs->trans('TmdSetupDelayDaysHelp') . '</td>';
print '<td><input type="number" min="0" max="365" class="maxwidth75" id="delay_days" name="delay_days" value="' . getDolGlobalInt('DOLITMD_DELAY_DAYS', 15) . '"> ' . $langs->trans('Days') . '</td>';
print '</tr>';
print '</table>';

// Invoicing
print load_fiche_titre($langs->trans('TmdSetupInvoicing'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>' . $langs->trans('Parameters') . '</td><td>' . $langs->trans('Description') . '</td><td>' . $langs->trans('Value') . '</td></tr>';
print '<tr class="oddeven"><td><label for="invoice_product">' . $langs->trans('TmdSetupInvoiceProduct') . '</label></td>';
print '<td>' . $langs->trans('TmdSetupInvoiceProductHelp') . '</td>';
print '<td>';
if (isModEnabled('invoice') && (isModEnabled('service') || isModEnabled('product'))) {
    print img_picto('', 'service', 'class="pictofixedwidth"') . $form->select_produits(getDolGlobalInt('DOLITMD_INVOICE_PRODUCT'), 'invoice_product', isModEnabled('service') ? 1 : '', 0, 0, 1, 2, '', 0, [], 0, '1', 0, 'minwidth300 maxwidth400 widthcentpercentminusx', 0, '', null, 1);
} else {
    print '<span class="opacitymedium">' . $langs->trans('TmdSetupInvoiceModules') . '</span>';
}
print '</td>';
print '</tr>';
if (isModEnabled('invoice')) {
    print '<input type="hidden" name="invoice_settings" value="1">';
    // Project of the invoices
    if (isModEnabled('project')) {
        require_once DOL_DOCUMENT_ROOT . '/core/class/html.formprojet.class.php';
        $formProject = new FormProjets($db);
        print '<tr class="oddeven"><td><label for="invoice_project">' . $langs->trans('TmdSetupInvoiceProject') . '</label></td>';
        print '<td>' . $langs->trans('TmdSetupInvoiceProjectHelp') . '</td>';
        print '<td>' . img_picto('', 'project', 'class="pictofixedwidth"') . $formProject->select_projects(-1, (string) getDolGlobalInt('DOLITMD_INVOICE_PROJECT'), 'invoice_project', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300 maxwidth400 widthcentpercentminusx') . '</td>';
        print '</tr>';
    }
    // Thirdparties invoiced one invoice per request: among those that have requests
    $socs  = [];
    $resql = $db->query('SELECT DISTINCT s.rowid, s.nom FROM ' . $db->prefix() . 'dolitmd_tmd AS t INNER JOIN ' . $db->prefix() . 'societe AS s ON s.rowid = t.fk_soc'
        . ' WHERE t.entity IN (' . getEntity('tmd') . ') AND t.status >= 0 ORDER BY s.nom');
    while ($resql && ($obj = $db->fetch_object($resql))) {
        $socs[(int) $obj->rowid] = (string) $obj->nom;
    }
    foreach (TmdInvoicer::perRequestThirdparties() as $socId) {
        if (!isset($socs[$socId])) {
            $socs[$socId] = dolitmd_thirdparty_name($socId) ?: '#' . $socId;
        }
    }
    print '<tr class="oddeven"><td><label for="invoice_per_request">' . $langs->trans('TmdSetupInvoicePerRequest') . '</label></td>';
    print '<td>' . $langs->trans('TmdSetupInvoicePerRequestHelp') . '</td>';
    print '<td>' . img_picto('', 'company', 'class="pictofixedwidth"') . Form::multiselectarray('invoice_per_request', $socs, TmdInvoicer::perRequestThirdparties(), 0, 0, 'minwidth300 maxwidth400 widthcentpercentminusx', 0, 0, '', '', $langs->transnoentities('TmdSetupInvoicePerThirdparty')) . '</td>';
    print '</tr>';
    // One line per requester, its requests listed
    print '<tr class="oddeven"><td><label for="invoice_group_by_requester">' . $langs->trans('TmdSetupInvoiceGroupByRequester') . '</label></td>';
    print '<td>' . $langs->trans('TmdSetupInvoiceGroupByRequesterHelp') . '</td>';
    print '<td>' . $form->selectyesno('invoice_group_by_requester', getDolGlobalInt('DOLITMD_INVOICE_GROUP_BY_REQUESTER'), 1) . '</td>';
    print '</tr>';
}
print '</table>';

print $form->buttonsSaveCancel('Save', '');

print '</form>';

// Automatic mails: off until switched on, each one written from its template
print load_fiche_titre($langs->trans('TmdSetupMails'), '<a href="' . dol_escape_htmltag(dolBuildUrl(DOL_URL_ROOT . '/admin/mails_templates.php', ['search_type_template' => TmdMailer::TEMPLATE_TYPE])) . '">' . img_picto('', 'email', 'class="pictofixedwidth"') . $langs->trans('TmdSetupMailsTemplates') . '</a>', '');
print '<span class="opacitymedium">' . $langs->trans('TmdSetupMailsHelp') . '</span>';
print '<table class="noborder centpercent margintoponly">';
print '<tr class="liste_titre"><td>' . $langs->trans('Parameters') . '</td><td>' . $langs->trans('Description') . '</td><td class="center">' . $langs->trans('Status') . '</td></tr>';
// The mail « request done » is not there: never automatic, it leaves from the button of the card once read again
foreach (['ack' => 'TmdSetupMailAck', 'late' => 'TmdSetupMailLate'] as $mail => $label) {
    print '<tr class="oddeven"><td><span class="nowraponall">' . $langs->trans($label) . '</span></td>';
    print '<td><span class="wordbreak">' . $langs->trans($label . 'Help') . '</span></td>';
    print '<td class="center">' . ajax_constantonoff(TmdMailer::MAILS[$mail]['const']) . '</td>';
    print '</tr>';
}
print '</table>';

// Public form of the DGD requests: off until switched on, the customers only (their address known) by default
$requestUrl = TmdPublicRequest::publicUrl();
print load_fiche_titre($langs->trans('TmdSetupPublicRequest'), '<a href="' . dol_escape_htmltag($requestUrl) . '" target="_blank" rel="noopener">' . img_picto('', 'globe', 'class="pictofixedwidth"') . $langs->trans('TmdSetupPublicRequestOpen') . '</a>', '');
print '<span class="opacitymedium">' . $langs->trans('TmdSetupPublicRequestHelp') . '</span>';
if (getDolGlobalInt('DOLITMD_PUBLIC_REQUEST') && !TmdPublicRequest::isAvailable($db)) {
    print info_admin($langs->trans('TmdSetupPublicRequestNoAssignee'), 0, 0, 'warning');
}
print '<table class="noborder centpercent margintoponly">';
print '<tr class="liste_titre"><td>' . $langs->trans('Parameters') . '</td><td>' . $langs->trans('Description') . '</td><td class="center">' . $langs->trans('Status') . '</td></tr>';
foreach (['DOLITMD_PUBLIC_REQUEST' => 'TmdSetupPublicRequestOn', 'DOLITMD_PUBLIC_REQUEST_ANY_SENDER' => 'TmdSetupPublicRequestAnySender'] as $const => $label) {
    print '<tr class="oddeven"><td><span class="nowraponall">' . $langs->trans($label) . '</span></td>';
    print '<td><span class="wordbreak">' . $langs->trans($label . 'Help') . '</span></td>';
    print '<td class="center">' . ajax_constantonoff($const) . '</td>';
    print '</tr>';
}
print '<tr class="oddeven"><td><span class="nowraponall">' . $langs->trans('TmdSetupPublicRequestUrl') . '</span></td>';
print '<td colspan="2">' . showValueWithClipboardCPButton(dol_escape_htmltag($requestUrl), 1, 'none') . '</td>';
print '</tr>';
print '</table>';

print dol_get_fiche_end();

// End of page
llxFooter();
$db->close();
