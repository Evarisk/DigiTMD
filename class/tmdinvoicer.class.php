<?php
/* Copyright (C) 2026 EVARISK <technique@evarisk.com>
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
 * \file    class/tmdinvoicer.class.php
 * \ingroup dolitmd
 * \brief   Invoices of the TMD requests: one draft invoice per thirdparty (or per request for the thirdparties chosen in
 *          the setup), one line per request (or one for all, detailed per requester) with what the customer needs to
 *          find it again
 */

// Load Dolibarr libraries
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';

// Load DoliTMD libraries
require_once __DIR__ . '/tmd.class.php';

/**
 * Class TmdInvoicer
 */
class TmdInvoicer
{
    /**
     * @var DoliDB Database handler
     */
    public $db;

    /**
     * @var string[] Invoices made (HTML links)
     */
    public $invoices = [];

    /**
     * @var string[] Requests left aside, with why
     */
    public $skipped = [];

    /**
     * @var string[] Errors
     */
    public $errors = [];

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
     * One draft invoice per thirdparty for the requests given (one per request for the thirdparties of the setup
     * DOLITMD_INVOICE_PER_REQUEST_SOCIDS), one line per request with the service of the setup (one for all, detailed per
     * requester, with DOLITMD_INVOICE_GROUP_BY_REQUESTER). The requests keep their invoice, their invoicing follows it (a draft first,
     * invoiced once it is validated, paid): their state, done, subcontracted and ticket stay as they are. A request
     * erroneous, deleted, without thirdparty, or with an invoice already (not abandoned) is left aside.
     *
     * @param  User  $user User invoicing
     * @param  int[] $ids  TMD requests
     * @return int         Invoices made, < 0 when nothing could start (setup, rights)
     */
    public function createInvoices(User $user, array $ids): int
    {
        global $langs, $mysoc;

        $langs->loadLangs(['bills', 'dolitmd@dolitmd']);
        if (!isModEnabled('invoice') || !$user->hasRight('facture', 'creer')) {
            $this->errors[] = $langs->transnoentities('NotEnoughPermissions');
            return -1;
        }
        $product = new Product($this->db);
        if (getDolGlobalInt('DOLITMD_INVOICE_PRODUCT') <= 0 || $product->fetch(getDolGlobalInt('DOLITMD_INVOICE_PRODUCT')) <= 0) {
            $this->errors[] = $langs->transnoentities('TmdInvoiceNoProduct');
            return -1;
        }

        // The invoicing of the requests read again first: an invoice abandoned or deleted since may be made again
        Tmd::refreshInvoiceStates($this->db);

        // Requests of each invoice: per thirdparty, or one by one for the thirdparties invoiced per request
        $perRequest = self::perRequestThirdparties();
        $groups     = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $tmd = new Tmd($this->db);
            if ($id <= 0 || $tmd->fetch($id) <= 0 || (int) $tmd->status === Tmd::STATUS_DELETED) {
                continue;
            }
            $why = $tmd->whyNotInvoiceable();
            if ($why !== '') {
                $this->skipped[] = $tmd->ref . ' : ' . $langs->transnoentities($why);
                continue;
            }
            $socId                                                                     = (int) $tmd->fk_soc;
            $groups[in_array($socId, $perRequest, true) ? $socId . '-' . $tmd->id : (string) $socId][] = $tmd;
        }

        $made = 0;
        foreach ($groups as $requests) {
            if ($this->invoiceRequests($user, $product, $requests, $mysoc)) {
                $made++;
            }
        }

        return $made;
    }

    /**
     * Thirdparties invoiced one invoice per request (setup): their purchase order on each invoice
     *
     * @return int[]
     */
    public static function perRequestThirdparties(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', getDolGlobalString('DOLITMD_INVOICE_PER_REQUEST_SOCIDS')))));
    }

    /**
     * Last invoice of a thirdparty that is not a draft: its customer reference and its terms are taken again
     *
     * @param  int         $socId Thirdparty
     * @return object|null        ref_client, fk_cond_reglement, fk_mode_reglement
     */
    protected function lastInvoice(int $socId): ?object
    {
        $obj = $this->db->getRow('SELECT ref_client, fk_cond_reglement, fk_mode_reglement FROM ' . $this->db->prefix() . 'facture'
            . ' WHERE fk_soc = ' . $socId . ' AND entity IN (' . getEntity('invoice') . ') AND fk_statut > ' . Facture::STATUS_DRAFT . ' AND type = ' . Facture::TYPE_STANDARD
            . ' ORDER BY datef DESC, rowid DESC');

        return is_object($obj) ? $obj : null;
    }

    /**
     * Customer reference of the invoice: the purchase order of the requests when they all have the same one (always,
     * for an invoice per request), else the one of the last invoice of the thirdparty (invoice per thirdparty only)
     *
     * @param  Tmd[]       $requests    Requests of the invoice
     * @param  object|null $lastInvoice Last invoice of the thirdparty
     * @param  bool        $perRequest  One invoice per request
     * @return string
     */
    protected function customerRef(array $requests, ?object $lastInvoice, bool $perRequest): string
    {
        $orders = array_values(array_unique(array_map(static fn (Tmd $tmd): string => trim((string) $tmd->order_ref), $requests)));
        if (count($orders) === 1 && $orders[0] !== '') {
            return $orders[0];
        }

        return !$perRequest && $lastInvoice !== null ? trim((string) $lastInvoice->ref_client) : '';
    }

    /**
     * Period invoiced, as the customer reads it: from the first day of the month of the first request received to the
     * last day of the month of the last one
     *
     * @param  Tmd[]  $requests Requests of the invoice
     * @return string           « (From … to …) », empty when no date is known
     */
    protected function periodText(array $requests): string
    {
        global $langs;

        $dates = array_filter(array_map(fn (Tmd $tmd): int => $this->time($tmd->date_mail), $requests));
        if (empty($dates)) {
            return '';
        }
        $first = min($dates);
        $last  = max($dates);
        $start = dol_get_first_day((int) dol_print_date($first, '%Y'), (int) dol_print_date($first, '%m'));
        $end   = dol_get_last_day((int) dol_print_date($last, '%Y'), (int) dol_print_date($last, '%m'));

        return $langs->transnoentities('TmdInvoicePeriod', dol_print_date($start, 'day'), dol_print_date($end, 'day'));
    }

    /**
     * A request on one line, in the line grouped per requester, as the invoices made by hand: « PB0094 - Cde X1675577 -
     * Thaïlande / IATA - 20/11/2026 ». The number of the document in bold: the one of the subcontractor (PB00xx), else
     * the reference of the request; then the order of the customer (Cde), the destination and the mode, the date of the
     * request. Nothing else of ours (ticket, subject of the mail, subcontracting as such)
     *
     * @param  Tmd    $tmd Request
     * @return string      HTML, on one line
     */
    public function requestText(Tmd $tmd): string
    {
        global $langs;

        $parts = ['<strong>' . dol_escape_htmltag($this->requestNumber($tmd)) . '</strong>'];
        $order = $this->documentNumber($tmd);
        if ($order !== '') {
            $parts[] = $langs->transnoentities('TmdInvoiceOrder', dol_escape_htmltag($order));
        }
        $route = implode(' / ', array_filter([trim((string) $tmd->destination), (string) Tmd::normalizeCategory($tmd->category)]));
        if ($route !== '') {
            $parts[] = dol_escape_htmltag($route);
        }
        $date = $this->time($tmd->date_mail);
        if ($date > 0) {
            $parts[] = dol_print_date($date, 'day');
        }

        return implode(' - ', $parts);
    }

    /**
     * Number of a request for the customer: the one of the subcontractor (PB00xx), else the reference of the request.
     * The first line of a request on a line of its own, the head of the request in the line grouped
     *
     * @param  Tmd    $tmd Request
     * @return string
     */
    public function requestNumber(Tmd $tmd): string
    {
        return trim((string) $tmd->subcontractor_ref) !== '' ? trim((string) $tmd->subcontractor_ref) : (string) $tmd->ref;
    }

    /**
     * Number of the document of the request (nomeref ID: X1674387, EV00001699), else the name of its document read
     * before it was apart. « Cde » in the line grouped
     *
     * @param  Tmd    $tmd Request
     * @return string
     */
    public function documentNumber(Tmd $tmd): string
    {
        return trim((string) $tmd->doc_ref) !== '' ? trim((string) $tmd->doc_ref) : trim((string) $tmd->software_ref);
    }

    /**
     * Name of the document of a request, as nomeref names it (« PB8 ADR ALLEMAGNE X1234567 »): the one read on its
     * document, else made of its type (mode), its destination and the number of its document
     *
     * @param  Tmd    $tmd Request
     * @return string
     */
    public function documentName(Tmd $tmd): string
    {
        if (trim((string) $tmd->software_ref) !== '') {
            return trim((string) $tmd->software_ref);
        }

        return implode(' ', array_filter([(string) Tmd::normalizeCategory($tmd->category), trim((string) $tmd->destination), trim((string) $tmd->doc_ref)], static fn (string $part): bool => $part !== ''));
    }

    /**
     * A request on a line of its own, one information per line, each one with its label:
     *
     *     N° de demande : TMD2611-0042
     *     Document : PB8 ADR ALLEMAGNE X1234567
     *     Date : 07/12/2026
     *     Demandeur : demandeur@client.example
     *
     * Its number (requestNumber(), in bold), the name of its document (documentName()), its date (of processing:
     * « done on »), its requester. A part unknown is left out
     *
     * @param  Tmd    $tmd Request
     * @return string      HTML, a few lines
     */
    public function requestBlock(Tmd $tmd): string
    {
        global $langs;

        $done  = $this->time($tmd->date_done);
        $parts = [
            'TmdInvoiceRequestNumber' => '<strong>' . dol_escape_htmltag($this->requestNumber($tmd)) . '</strong>',
            'TmdInvoiceDocument'      => dol_escape_htmltag($this->documentName($tmd)),
            'TmdInvoiceDate'          => $done > 0 ? dol_print_date($done, 'day') : '',
            'TmdInvoiceRequester'     => dol_escape_htmltag(trim((string) $tmd->email_from)),
        ];
        $lines = [];
        foreach ($parts as $key => $value) {
            if ($value !== '') {
                $lines[] = $langs->transnoentities($key, $value);
            }
        }

        return implode('<br>', $lines);
    }

    /**
     * Lines of the invoice, as the model of the invoices. One per request, the most recent first (requestBlock()). Or,
     * grouped by requester (setup), one line for all of them, its quantity their number: the description of the service,
     * the requests of each requester (in the order of their first one, requestText()), then the period invoiced
     *
     * @param  Tmd[]        $requests Requests of the invoice
     * @param  Product|null $product  Service invoiced (its description opens the line grouped)
     * @return array<int,array{desc:string,qty:int,requests:Tmd[]}>
     */
    public function invoiceLines(array $requests, ?Product $product = null): array
    {
        global $langs;

        if (!getDolGlobalInt('DOLITMD_INVOICE_GROUP_BY_REQUESTER')) {
            usort($requests, fn (Tmd $a, Tmd $b): int => [$this->time($b->date_mail), (int) $b->id] <=> [$this->time($a->date_mail), (int) $a->id]);

            return array_map(fn (Tmd $tmd): array => ['desc' => $this->requestBlock($tmd), 'qty' => 1, 'requests' => [$tmd]], $requests);
        }

        usort($requests, fn (Tmd $a, Tmd $b): int => [$this->time($a->date_mail), (int) $a->id] <=> [$this->time($b->date_mail), (int) $b->id]);
        $perRequester = [];
        foreach ($requests as $tmd) {
            $perRequester[strtolower(trim((string) $tmd->email_from))][] = $tmd;
        }
        $desc = [];
        if ($product !== null && trim((string) $product->description) !== '') {
            $desc[] = dol_htmlentitiesbr(trim((string) $product->description)) . '<br>';
        }
        $desc[] = '<u>' . $langs->transnoentities('TmdInvoiceDetail', count($requests)) . '</u>';
        $desc[] = $langs->transnoentities('TmdInvoiceDetailColumns');
        foreach ($perRequester as $email => $own) {
            $desc[] = '<br><strong>' . dol_escape_htmltag($email !== '' ? $email : $langs->transnoentities('TmdInvoiceNoRequester')) . '</strong> ' . $langs->transnoentities('TmdInvoiceRequesterCount', count($own));
            foreach ($own as $tmd) {
                $desc[] = $this->requestText($tmd);
            }
        }
        $period = $this->periodText($requests);
        if ($period !== '') {
            $desc[] = $period;
        }

        return [['desc' => implode('<br>', $desc), 'qty' => count($requests), 'requests' => $requests]];
    }

    /**
     * The draft invoice of requests of one thirdparty: its terms (those of the thirdparty, else of its last invoice),
     * the project of the setup, its customer reference
     *
     * @param  User    $user     User
     * @param  Product $product  Service invoiced
     * @param  Tmd[]   $requests Requests of the invoice, of the same thirdparty
     * @param  Societe $mysoc    Company
     * @return bool
     */
    protected function invoiceRequests(User $user, Product $product, array $requests, $mysoc): bool
    {
        $socId      = (int) $requests[0]->fk_soc;
        $thirdparty = new Societe($this->db);
        if ($thirdparty->fetch($socId) <= 0) {
            return false;
        }
        $price       = $product->getSellPrice($mysoc, $thirdparty);
        $lastInvoice = $this->lastInvoice($socId);
        $perRequest  = in_array($socId, self::perRequestThirdparties(), true);

        $this->db->begin();

        $invoice                    = new Facture($this->db);
        $invoice->socid             = $socId;
        $invoice->type              = Facture::TYPE_STANDARD;
        $invoice->date              = dol_now();
        $invoice->cond_reglement_id = (int) $thirdparty->cond_reglement_id ?: ($lastInvoice !== null ? (int) $lastInvoice->fk_cond_reglement : 0);
        $invoice->mode_reglement_id = (int) $thirdparty->mode_reglement_id ?: ($lastInvoice !== null ? (int) $lastInvoice->fk_mode_reglement : 0);
        $invoice->ref_client        = $this->customerRef($requests, $lastInvoice, $perRequest);
        if (getDolGlobalInt('DOLITMD_INVOICE_PROJECT') > 0 && isModEnabled('project')) {
            $invoice->fk_project = getDolGlobalInt('DOLITMD_INVOICE_PROJECT');
        }
        if ($invoice->create($user) <= 0) {
            $this->errors[] = $thirdparty->name . ' : ' . $invoice->error . ' ' . implode(', ', (array) $invoice->errors);
            $this->db->rollback();
            return false;
        }

        foreach ($this->invoiceLines($requests, $product) as $line) {
            $result = $invoice->addline($line['desc'], (float) $price['pu_ht'], $line['qty'], (float) $price['tva_tx'], 0, 0, (int) $product->id, 0, '', '', 0, 0, 0, 'HT', 0, (int) $product->type);
            if ($result <= 0) {
                $this->errors[] = $line['requests'][0]->ref . ' : ' . $invoice->error;
                $this->db->rollback();
                return false;
            }
        }

        // The requests keep their invoice (its link on the ticket, for us only): a draft for now, their invoicing
        // follows it. Their state, done and subcontracted stay as they are
        foreach ($requests as $tmd) {
            if ($tmd->fk_ticket > 0) {
                $invoice->add_object_linked('ticket', (int) $tmd->fk_ticket);
            }
            $tmd->fk_facture = $invoice->id;
            if ($tmd->update($user) <= 0) {
                $this->errors[] = $tmd->ref . ' : ' . $tmd->error;
                $this->db->rollback();
                return false;
            }
        }
        if (Tmd::refreshInvoiceStates($this->db, (int) $invoice->id) < 0) {
            $this->errors[] = $thirdparty->name . ' : ' . $this->db->lasterror();
            $this->db->rollback();
            return false;
        }

        $this->db->commit();
        $invoice->fetch($invoice->id);
        $this->invoices[] = $invoice->getNomUrl(1) . ' — ' . $thirdparty->getNomUrl(1) . ' (' . count($requests) . ')';

        return true;
    }

    /**
     * An invoice deleted: its requests lose it, not invoiced any more (they may be invoiced again); their state stays
     * as it is (trigger BILL_DELETE, before the invoice is gone)
     *
     * @param  int $invoiceId Invoice deleted
     * @return int            Requests changed, < 0 on error
     */
    public function forgetInvoice(int $invoiceId): int
    {
        $sql   = 'UPDATE ' . $this->db->prefix() . 'dolitmd_tmd SET fk_facture = NULL, invoiced = ' . Tmd::INVOICE_NONE . ', date_invoiced = NULL, fk_user_invoiced = NULL WHERE fk_facture = ' . $invoiceId;
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->errors[] = $this->db->lasterror();
            return -1;
        }

        return (int) $this->db->affected_rows($resql);
    }

    /**
     * Timestamp of a date of a request, read from the database or already one
     *
     * @param  int|string|null $date Date
     * @return int                   0 when none
     */
    protected function time($date): int
    {
        return is_numeric($date) ? (int) $date : (int) $this->db->jdate($date);
    }
}
