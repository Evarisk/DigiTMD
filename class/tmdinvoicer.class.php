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
 *          the setup), one line per request (or per requester) with what the customer needs to find it again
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
     * DOLITMD_INVOICE_PER_REQUEST_SOCIDS), one line per request with the service of the setup (one per requester with
     * DOLITMD_INVOICE_GROUP_BY_REQUESTER). The requests keep their invoice, their invoicing follows it (a draft first,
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
     * @return string           « Period invoiced: from … to … », empty when no date is known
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
     * What the customer reads of a request on the invoice, never anything of ours (subcontracting, ticket, subject of
     * the mail, reference of the request): its document, its purchase order, its mode and destination, when and by whom
     * it was asked
     *
     * @param  Tmd    $tmd       Request
     * @param  bool   $requester With the requester (a line per request; not when the line is the one of the requester)
     * @return string            One line of text
     */
    public function requestText(Tmd $tmd, bool $requester = true): string
    {
        global $langs;

        $parts = [];
        if (trim((string) $tmd->doc_ref) !== '') {
            $parts[] = $langs->transnoentities('TmdDocRef') . ' : ' . trim((string) $tmd->doc_ref);
        } elseif (trim((string) $tmd->software_ref) !== '') {
            // The name of the document of the customer, before its number was read apart
            $parts[] = $langs->transnoentities('TmdDocument') . ' : ' . trim((string) $tmd->software_ref);
        }
        if (trim((string) $tmd->order_ref) !== '') {
            $parts[] = $langs->transnoentities('TmdOrderRef') . ' : ' . trim((string) $tmd->order_ref);
        }
        $route = trim(implode(' – ', array_filter([(string) Tmd::normalizeCategory($tmd->category), trim((string) $tmd->destination)])));
        if ($route !== '') {
            $parts[] = $route;
        }
        $date  = $this->time($tmd->date_mail);
        $asked = $date > 0 ? $langs->transnoentities('TmdInvoiceAskedOn', dol_print_date($date, 'day')) : '';
        if ($requester && trim((string) $tmd->email_from) !== '') {
            $asked = trim($asked . ' ' . $langs->transnoentities('TmdInvoiceAskedBy', trim((string) $tmd->email_from)));
        }
        if ($asked !== '') {
            $parts[] = $asked;
        }

        return implode(' · ', $parts);
    }

    /**
     * Lines of the invoice: one per request, by date of reception, or one per requester (setup), the requests of each
     * listed in its description, as the invoices made by hand did
     *
     * @param  Tmd[] $requests Requests of the invoice
     * @return array<int,array{desc:string,qty:int,requests:Tmd[]}>
     */
    public function invoiceLines(array $requests): array
    {
        global $langs;

        usort($requests, fn (Tmd $a, Tmd $b): int => [$this->time($a->date_mail), (int) $a->id] <=> [$this->time($b->date_mail), (int) $b->id]);
        if (!getDolGlobalInt('DOLITMD_INVOICE_GROUP_BY_REQUESTER')) {
            return array_map(fn (Tmd $tmd): array => ['desc' => $this->requestText($tmd), 'qty' => 1, 'requests' => [$tmd]], $requests);
        }

        $perRequester = [];
        foreach ($requests as $tmd) {
            $perRequester[strtolower(trim((string) $tmd->email_from))][] = $tmd;
        }
        $lines = [];
        foreach ($perRequester as $email => $own) {
            $desc = $email !== '' ? $langs->transnoentities('TmdInvoiceRequestsOf', $email) : $langs->transnoentities('TmdInvoiceRequests');
            foreach ($own as $tmd) {
                $desc .= "\n- " . $this->requestText($tmd, false);
            }
            $lines[] = ['desc' => $desc, 'qty' => count($own), 'requests' => $own];
        }

        return $lines;
    }

    /**
     * The draft invoice of requests of one thirdparty: its terms (those of the thirdparty, else of its last invoice),
     * the project of the setup, its customer reference, the period invoiced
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
        $invoice->note_public       = $this->periodText($requests);
        if (getDolGlobalInt('DOLITMD_INVOICE_PROJECT') > 0 && isModEnabled('project')) {
            $invoice->fk_project = getDolGlobalInt('DOLITMD_INVOICE_PROJECT');
        }
        if ($invoice->create($user) <= 0) {
            $this->errors[] = $thirdparty->name . ' : ' . $invoice->error . ' ' . implode(', ', (array) $invoice->errors);
            $this->db->rollback();
            return false;
        }

        foreach ($this->invoiceLines($requests) as $line) {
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
