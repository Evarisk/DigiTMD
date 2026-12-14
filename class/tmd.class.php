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
 * \file    class/tmd.class.php
 * \ingroup dolitmd
 * \brief   TMD request: a mail received on the TMD mailbox (or typed by hand) and its ticket
 */

// Load Dolibarr libraries
require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';

// Load Saturne libraries
dol_include_once('/saturne/class/saturneobject.class.php');

/**
 * Class for TMD request
 */
class Tmd extends SaturneObject
{
    /**
     * @var string Module name
     */
    public $module = 'dolitmd';

    /**
     * @var string Element type of object
     */
    public $element = 'tmd';

    /**
     * @var string Name of table without prefix where object is stored
     */
    public $table_element = 'dolitmd_tmd';

    /**
     * @var int Does this object support multicompany module ?
     */
    public $ismultientitymanaged = 1;

    /**
     * @var int Does object support extrafields ? 0 = No, 1 = Yes
     */
    public $isextrafieldmanaged = 0;

    /**
     * @var int<0,1> Does object support category module ? 0 = No, 1 = Yes
     *               No: the module declares no tag type, there is no table categorie_tmd (Saturne defaults to 1)
     */
    public int $isCategoryManaged = 0;

    /**
     * @var string Field linking a line to its request: read by the list of the files of the tab Documents
     *             (core/tpl/ajaxrow.tpl.php warns when it is empty), a request has no line
     */
    public $fk_element = 'fk_tmd';

    /**
     * @var string Name of icon for tmd
     */
    public string $picto = 'fontawesome_fa-truck-moving_fas_#E67E22';

    /**
     * Characters of the tracking numbers (Crockford's base 32: no I, L, O nor U, read back from a paper or a phone)
     */
    public const TRACK_ID_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /**
     * The state of the work only, given by the tick done: pending, done, or erroneous when chosen so (a mail that is no
     * request: greyed in the list, never late nor invoiced, its ticket cancelled). The subcontracting (a tick and the
     * subcontractor) and the invoicing (read on the invoice) are apart: a request may be subcontracted, done and paid.
     * A request subcontracted becomes done by default (stampFlags()), its state may be changed afterwards
     */
    public const STATUS_DELETED   = -1;
    public const STATUS_PENDING   = 0;
    public const STATUS_DONE      = 1;
    public const STATUS_ERRONEOUS = 4;

    /**
     * Former states, turned by sql/update.sql: invoiced (2) is read on the invoice now, subcontracted (3) is a tick
     */
    public const LEGACY_STATUS_INVOICED      = 2;
    public const LEGACY_STATUS_SUBCONTRACTED = 3;

    /**
     * States without tick a request keeps while done is not ticked (else it is pending), never late
     */
    public const STATES_ASIDE = [self::STATUS_ERRONEOUS];

    /**
     * Translation keys of the states, in the order of the choices
     */
    public const STATE_LABELS = [self::STATUS_PENDING => 'TmdStatusPending', self::STATUS_DONE => 'TmdStatusDone', self::STATUS_ERRONEOUS => 'TmdStatusErroneous'];

    /**
     * Invoicing of a request (column invoiced): read on its invoice only, never ticked (Tmd::refreshInvoiceStates()).
     * None (no invoice, or abandoned), draft (made, not issued yet), invoiced (issued, not paid), paid. Legacy: ticked
     * « invoiced » by hand before, without invoice: kept invoiced, never invoiced again
     */
    public const INVOICE_NONE   = 0;
    public const INVOICE_DRAFT  = 1;
    public const INVOICE_ISSUED = 2;
    public const INVOICE_PAID   = 3;
    public const INVOICE_LEGACY = 4;

    /**
     * Invoicing states that are invoiced: issued, paid, or legacy
     */
    public const INVOICES_BILLED = [self::INVOICE_ISSUED, self::INVOICE_PAID, self::INVOICE_LEGACY];

    /**
     * Translation keys of the invoicing states
     */
    public const INVOICE_LABELS = [self::INVOICE_NONE => 'TmdInvoiceNone', self::INVOICE_DRAFT => 'TmdInvoiceDraft', self::INVOICE_ISSUED => 'TmdInvoiceIssued', self::INVOICE_PAID => 'TmdInvoicePaid', self::INVOICE_LEGACY => 'TmdInvoiceLegacy'];

    /**
     * Categories of a request: the regulation of the transport, road, air or sea
     */
    public const CATEGORIES = ['ADR', 'IATA', 'IMDG'];

    /**
     * Words of a subject naming each category
     */
    public const CATEGORY_PATTERNS = [
        'ADR'  => '\bADR\b',
        'IATA' => '\bIATA\b|\ba(?:é|e)rien(?:ne)?s?\b',
        'IMDG' => '\bIMDG\b|\bmaritimes?\b',
    ];

    /**
     * Words of the text of a mail naming each category: the ones of a subject, plus the plane and the ship. Never the
     * road nor the truck: every transport has a road part, by air or by sea too
     */
    public const CATEGORY_BODY_PATTERNS = [
        'ADR'  => '\bADR\b',
        'IATA' => '\bIATA\b|\ba(?:é|e)rien(?:ne)?s?\b|\bavions?\b',
        'IMDG' => '\bIMDG\b|\bmaritimes?\b|\bbateaux?\b|\bnavires?\b',
    ];

    /**
     * Picto of a request by its category: the truck (road, and no category: the picto of the module), the plane, the ship
     */
    public const CATEGORY_PICTOS = ['ADR' => 'fa-truck-moving', 'IATA' => 'fa-plane', 'IMDG' => 'fa-ship'];

    /**
     * Categories done by the subcontractor: by air and by sea. A request of one of them is subcontracted on its creation
     * (create()), so done by default, and nothing leaves to its customer: neither the mail of the new ticket, nor the
     * acknowledgement, nor the mail of the ticket closed. The subcontractor answers him
     */
    public const SUBCONTRACTED_CATEGORIES = ['IATA', 'IMDG'];

    /**
     * Countries of Europe (ISO 3166 codes), with the countries partly in Europe (Turkey, Russia, the Caucasus,
     * Kazakhstan): the road can go there. Any other country is reached by air or by sea, never by the ADR alone
     */
    public const EUROPE_COUNTRIES = [
        'AD', 'AL', 'AM', 'AT', 'AX', 'AZ', 'BA', 'BE', 'BG', 'BY', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FO',
        'FR', 'GB', 'GE', 'GG', 'GI', 'GR', 'HR', 'HU', 'IE', 'IM', 'IS', 'IT', 'JE', 'KZ', 'LI', 'LT', 'LU', 'LV', 'MC',
        'MD', 'ME', 'MK', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'RS', 'RU', 'SE', 'SI', 'SJ', 'SK', 'SM', 'TR', 'UA', 'VA',
        'XK',
    ];

    /**
     * Names of countries the dictionary of Dolibarr does not have (short names, old names, parts of the world), with
     * their code: ZZ for a part of the world outside Europe
     */
    public const COUNTRY_ALIASES = [
        'USA' => 'US', 'U.S.A.' => 'US', 'Amérique' => 'ZZ', 'Amériques' => 'ZZ', 'America' => 'ZZ', 'Afrique' => 'ZZ',
        'Africa' => 'ZZ', 'Asie' => 'ZZ', 'Asia' => 'ZZ', 'Océanie' => 'ZZ', 'Oceania' => 'ZZ', 'Antilles' => 'ZZ',
        'DOM-TOM' => 'ZZ', 'DOM TOM' => 'ZZ', 'Outre-mer' => 'ZZ', 'Dubaï' => 'AE', 'Abu Dhabi' => 'AE', 'Emirats' => 'AE',
        'UAE' => 'AE', 'Corée' => 'KR', 'Korea' => 'KR', 'Taïwan' => 'TW', 'Vietnam' => 'VN', 'Birmanie' => 'MM',
        'Guyane' => 'GF', 'Polynésie' => 'PF', 'Tahiti' => 'PF', 'Ile Maurice' => 'MU', 'La Réunion' => 'RE', 'Ile de la Réunion' => 'RE', 'Russie' => 'RU', 'Tchéquie' => 'CZ',
        'Tchèque' => 'CZ', 'Angleterre' => 'GB', 'Ecosse' => 'GB', 'Grande-Bretagne' => 'GB', 'UK' => 'GB',
        'Hollande' => 'NL', 'Kosovo' => 'XK',
    ];

    /**
     * Names of countries that are also usual words, first names or places of France (« suite à la réunion »,
     * « Maurice », « incident bénin », « Saint-Martin »): read in a subject or the name of a document, never in the
     * text of a mail
     */
    public const COUNTRY_NAMES_TITLE_ONLY = [
        'REUNION', 'LA REUNION', 'MAURICE', 'DOMINIQUE', 'GRENADE', 'BENIN', 'SALVADOR', 'MONTSERRAT', 'SAINT MARTIN',
        'SAINTE HELENE', 'SAINT BARTHELEMY', 'SAINTE LUCIE', 'CHAD', 'JORDAN',
    ];

    /**
     * @var array Array with all fields and their property. Do not use it as a static var. It may be modified by constructor
     */
    public $fields = [
        'rowid'            => ['type' => 'integer',      'label' => 'TechnicalID',      'enabled' => 1, 'position' => 1,   'notnull' => 1, 'visible' => 0, 'noteditable' => 1, 'index' => 1, 'comment' => 'Id'],
        'ref'              => ['type' => 'varchar(128)', 'label' => 'Ref',              'enabled' => 1, 'position' => 10,  'notnull' => 1, 'visible' => 4, 'noteditable' => 1, 'default' => '(PROV)', 'index' => 1, 'searchall' => 1, 'showoncombobox' => 1, 'validate' => 1],
        'ref_ext'          => ['type' => 'varchar(128)', 'label' => 'RefExt',           'enabled' => 1, 'position' => 20,  'notnull' => 0, 'visible' => 0],
        'entity'           => ['type' => 'integer',      'label' => 'Entity',           'enabled' => 1, 'position' => 30,  'notnull' => 1, 'visible' => 0, 'index' => 1],
        // In the list: the request, its thirdparty, its state and ticks, the nomeref ID, then the mail
        // The empty key: the inline select of the list offers « none » (the filter of the list leaves it out)
        'category'         => ['type' => 'varchar(8)',   'label' => 'TmdCategory',      'enabled' => 1, 'position' => 35,  'notnull' => 0, 'visible' => 1, 'index' => 1, 'arrayofkeyval' => ['' => '', 'ADR' => 'ADR', 'IATA' => 'IATA', 'IMDG' => 'IMDG'], 'csslist' => 'center nowraponall', 'help' => 'TmdCategoryHelp'],
        'date_mail'        => ['type' => 'datetime',     'label' => 'TmdDateMail',     'enabled' => 1, 'position' => 40,  'notnull' => 0, 'visible' => 1, 'noedit' => 1, 'csslist' => 'nowraponall'],
        'date_due'         => ['type' => 'date',         'label' => 'TmdDateDue',       'enabled' => 1, 'position' => 45,  'notnull' => 0, 'visible' => 1, 'index' => 1, 'csslist' => 'nowraponall', 'help' => 'TmdDateDueHelp'],
        'fk_soc'           => ['type' => 'integer:Societe:societe/class/societe.class.php:1', 'label' => 'ThirdParty', 'picto' => 'company', 'enabled' => 'isModEnabled("societe")', 'position' => 50, 'notnull' => 0, 'visible' => 1, 'index' => 1, 'css' => 'maxwidth500 widthcentpercentminusxx', 'csslist' => 'tdoverflowmax150'],
        'fk_socpeople'     => ['type' => 'integer:Contact:contact/class/contact.class.php:1', 'label' => 'Contact', 'picto' => 'contact', 'enabled' => 'isModEnabled("societe")', 'position' => 55, 'notnull' => 0, 'visible' => -1, 'css' => 'maxwidth500 widthcentpercentminusxx', 'csslist' => 'tdoverflowmax150'],
        'status'           => ['type' => 'smallint',     'label' => 'TmdState',         'enabled' => 1, 'position' => 60,  'notnull' => 1, 'visible' => 5, 'default' => 0, 'index' => 1, 'arrayofkeyval' => [0 => 'TmdStatusPending', 1 => 'TmdStatusDone', 4 => 'TmdStatusErroneous'], 'searchmulti' => 1, 'csslist' => 'center nowraponall', 'help' => 'TmdStateHelp'],
        // Done, subcontracted and invoiced: one column « Follow-up » in the list (three pictos, the column of done), each
        // one on the card. Invoiced is read on the invoice, never typed (its column: filters of the list)
        'done'             => ['type' => 'smallint',     'label' => 'TmdDone',          'enabled' => 1, 'position' => 65,  'notnull' => 1, 'visible' => 1, 'default' => 0, 'arrayofkeyval' => [0 => 'No', 1 => 'Yes'], 'csslist' => 'center nowraponall'],
        'subcontracted'    => ['type' => 'smallint',     'label' => 'TmdSubcontracted', 'enabled' => 1, 'position' => 68,  'notnull' => 1, 'visible' => -1, 'default' => 0, 'arrayofkeyval' => [0 => 'No', 1 => 'Yes'], 'csslist' => 'center nowraponall', 'help' => 'TmdSubcontractedHelp'],
        'invoiced'         => ['type' => 'smallint',     'label' => 'TmdInvoiced',      'enabled' => 1, 'position' => 70,  'notnull' => 1, 'visible' => -5, 'default' => 0, 'noteditable' => 1, 'noedit' => 1, 'arrayofkeyval' => self::INVOICE_LABELS, 'searchmulti' => 1, 'csslist' => 'center nowraponall', 'help' => 'TmdInvoicedHelp'],
        // The subcontracting: who did it for us, its number for the request, what it cost (the invoice of the
        // subcontractor checked against ours)
        'fk_subcontractor'   => ['type' => 'integer:Societe:societe/class/societe.class.php:1:((fournisseur:=:1) AND (status:=:1))', 'label' => 'TmdSubcontractor', 'picto' => 'company', 'enabled' => 'isModEnabled("societe")', 'position' => 92, 'notnull' => 0, 'visible' => -1, 'css' => 'maxwidth500 widthcentpercentminusxx', 'csslist' => 'tdoverflowmax150', 'help' => 'TmdSubcontractorHelp'],
        'subcontractor_ref'  => ['type' => 'varchar(64)', 'label' => 'TmdSubcontractorRef', 'enabled' => 1, 'position' => 93, 'notnull' => 0, 'visible' => -1, 'searchall' => 1, 'css' => 'minwidth200', 'csslist' => 'nowraponall', 'help' => 'TmdSubcontractorRefHelp'],
        'subcontractor_cost' => ['type' => 'price',       'label' => 'TmdSubcontractorCost', 'enabled' => 1, 'position' => 94, 'notnull' => 0, 'visible' => -1, 'isameasure' => 1, 'css' => 'maxwidth100', 'csslist' => 'right nowraponall'],
        'software_ref'     => ['type' => 'varchar(128)', 'label' => 'TmdSoftwareRef',   'enabled' => 1, 'position' => 75,  'notnull' => 0, 'visible' => 1, 'searchall' => 1, 'css' => 'minwidth200', 'csslist' => 'minwidth100', 'help' => 'TmdSoftwareRefHelp'],
        // What the customer reads to find its request again (on the invoice): its order number (doc_ref: the nomeref ID,
        // read from the name of the document or from the subject, « Cde » on the invoice), its purchase order (customer
        // reference of the invoice), its destination (the mode: category)
        'doc_ref'          => ['type' => 'varchar(32)',  'label' => 'TmdDocRef',        'enabled' => 1, 'position' => 76,  'notnull' => 0, 'visible' => 1, 'searchall' => 1, 'css' => 'minwidth150', 'csslist' => 'nowraponall', 'help' => 'TmdDocRefHelp'],
        'order_ref'        => ['type' => 'varchar(64)',  'label' => 'TmdOrderRef',      'enabled' => 1, 'position' => 77,  'notnull' => 0, 'visible' => 1, 'searchall' => 1, 'css' => 'minwidth150', 'csslist' => 'nowraponall', 'help' => 'TmdOrderRefHelp'],
        'destination'      => ['type' => 'varchar(128)', 'label' => 'TmdDestination',   'enabled' => 1, 'position' => 78,  'notnull' => 0, 'visible' => 1, 'searchall' => 1, 'css' => 'minwidth200', 'csslist' => 'tdoverflowmax150', 'help' => 'TmdDestinationHelp'],
        'fk_ticket'        => ['type' => 'integer:Ticket:ticket/class/ticket.class.php', 'label' => 'Ticket', 'picto' => 'ticket', 'enabled' => 'isModEnabled("ticket")', 'position' => 80, 'notnull' => 0, 'visible' => 1, 'noteditable' => 1, 'index' => 1, 'csslist' => 'nowraponall'],
        'label'            => ['type' => 'varchar(255)', 'label' => 'TmdSubject',       'enabled' => 1, 'position' => 85,  'notnull' => 0, 'visible' => 1, 'noedit' => 1, 'searchall' => 1, 'css' => 'minwidth300 widthcentpercentminusxx', 'csslist' => 'tdoverflowmax150', 'showoncombobox' => 2],
        'nb_replies'       => ['type' => 'integer',      'label' => 'TmdReplies',       'enabled' => 1, 'position' => 87,  'notnull' => 1, 'visible' => -5, 'default' => 0, 'noteditable' => 1, 'noedit' => 1, 'csslist' => 'center'],
        'date_last_reply'  => ['type' => 'datetime',     'label' => 'TmdDateLastReply', 'enabled' => 1, 'position' => 88,  'notnull' => 0, 'visible' => -5, 'noteditable' => 1, 'noedit' => 1, 'csslist' => 'nowraponall'],
        'fk_facture'       => ['type' => 'integer:Facture:compta/facture/class/facture.class.php', 'label' => 'TmdInvoice', 'picto' => 'bill', 'enabled' => 'isModEnabled("invoice")', 'position' => 89, 'notnull' => 0, 'visible' => -2, 'noteditable' => 1, 'index' => 1, 'csslist' => 'nowraponall'],
        'email_from'       => ['type' => 'email',        'label' => 'TmdEmailFrom',     'enabled' => 1, 'position' => 90,  'notnull' => 0, 'visible' => -1, 'noedit' => 1, 'searchall' => 1, 'css' => 'minwidth300', 'csslist' => 'tdoverflowmax150'],
        // Who did the request: the one who sent « request done » from the card, else the one who ticked done (never the
        // person the ticket is assigned to as such). A column of the list, next to the follow-up, the photo alone
        // (ActionsDolitmd::saturnePrintFieldListLoopObject()); on the card under done, photo and name
        // Done on: stamped when done is ticked, typed on the card for the day the request was really done (the DGD
        // sent), the date of its line of invoice. Not edited in the list
        'date_done'        => ['type' => 'datetime',     'label' => 'TmdDateDone',      'enabled' => 1, 'position' => 66,  'notnull' => 0, 'visible' => -1, 'noedit' => 1, 'help' => 'TmdDateDoneHelp'],
        'fk_user_done'     => ['type' => 'integer:User:user/class/user.class.php', 'label' => 'TmdUserDone', 'picto' => 'user', 'enabled' => 1, 'position' => 67, 'notnull' => 0, 'visible' => 5, 'noteditable' => 1, 'foreignkey' => 'user.rowid', 'csslist' => 'center', 'help' => 'TmdUserDoneHelp'],
        'date_invoiced'    => ['type' => 'date',         'label' => 'TmdDateInvoiced',  'enabled' => 1, 'position' => 140, 'notnull' => 0, 'visible' => -5, 'noteditable' => 1, 'noedit' => 1],
        'fk_user_invoiced' => ['type' => 'integer:User:user/class/user.class.php', 'label' => 'TmdUserInvoiced', 'picto' => 'user', 'enabled' => 1, 'position' => 145, 'notnull' => 0, 'visible' => -5, 'noteditable' => 1, 'foreignkey' => 'user.rowid'],
        'message_id'       => ['type' => 'varchar(255)', 'label' => 'TmdMessageId',     'enabled' => 1, 'position' => 150, 'notnull' => 0, 'visible' => 0, 'noteditable' => 1],
        'track_id'         => ['type' => 'varchar(32)',  'label' => 'TmdTrackId',       'enabled' => 1, 'position' => 155, 'notnull' => 0, 'visible' => 0, 'noteditable' => 1],
        'date_creation'    => ['type' => 'datetime',     'label' => 'DateCreation',     'enabled' => 1, 'position' => 160, 'notnull' => 1, 'visible' => -2],
        'tms'              => ['type' => 'timestamp',    'label' => 'DateModification', 'enabled' => 1, 'position' => 170, 'notnull' => 0, 'visible' => 0],
        'import_key'       => ['type' => 'varchar(14)',  'label' => 'ImportId',         'enabled' => 1, 'position' => 180, 'notnull' => 0, 'visible' => 0],
        'fk_user_creat'    => ['type' => 'integer:User:user/class/user.class.php', 'label' => 'UserAuthor', 'picto' => 'user', 'enabled' => 1, 'position' => 190, 'notnull' => 1, 'visible' => 0, 'foreignkey' => 'user.rowid'],
        'fk_user_modif'    => ['type' => 'integer:User:user/class/user.class.php', 'label' => 'UserModif',  'picto' => 'user', 'enabled' => 1, 'position' => 200, 'notnull' => 0, 'visible' => 0, 'foreignkey' => 'user.rowid'],
    ];

    /**
     * @var int ID
     */
    public int $rowid;

    /**
     * @var string Ref
     */
    public $ref;

    /**
     * @var string Ref ext
     */
    public $ref_ext;

    /**
     * @var int Entity
     */
    public $entity;

    /**
     * @var int|string Creation date
     */
    public $date_creation;

    /**
     * @var int|string Timestamp
     */
    public $tms;

    /**
     * @var string Import key
     */
    public $import_key;

    /**
     * @var int Status
     */
    public $status = self::STATUS_PENDING;

    /**
     * @var string|null Subject of the mail
     */
    public $label;

    /**
     * @var string|null Category: ADR, IATA or IMDG (self::CATEGORIES), null when not known
     */
    public $category;

    /**
     * @var string|null Identifier of the request in nomeref (ID nomeref)
     */
    public $software_ref;

    /**
     * @var int|null Thirdparty
     */
    public $fk_soc;

    /**
     * @var int|null Contact
     */
    public $fk_socpeople;

    /**
     * @var int|null Ticket
     */
    public $fk_ticket;

    /**
     * @var string|null Sender of the mail
     */
    public $email_from;

    /**
     * @var string|null Message-ID of the mail (one request per mail)
     */
    public $message_id;

    /**
     * @var string|null Tracking number of the public page of the request (XXXX-XXXX-XXXX-XXXX)
     */
    public $track_id;

    /**
     * @var int|string|null Date of the mail
     */
    public $date_mail;

    /**
     * @var int|string|null Deadline of the request (date of the mail + the delay of the setup)
     */
    public $date_due;

    /**
     * @var int Answers of the sender added to the ticket
     */
    public $nb_replies = 0;

    /**
     * @var int|string|null Date of the last answer
     */
    public $date_last_reply;

    /**
     * @var int|null Invoice of the request
     */
    public $fk_facture;

    /**
     * @var int Done
     */
    public $done = 0;

    /**
     * @var int|string|null Date done
     */
    public $date_done;

    /**
     * @var int|null User who ticked done
     */
    public $fk_user_done;

    /**
     * @var int Invoicing, read on the invoice: a key of self::INVOICE_LABELS
     */
    public $invoiced = 0;

    /**
     * @var int|string|null Date of the invoice, once issued
     */
    public $date_invoiced;

    /**
     * @var int|null User who issued the invoice (who ticked invoiced, for a legacy one)
     */
    public $fk_user_invoiced;

    /**
     * @var int Subcontracted: done by a subcontractor, never late, its ticket closed
     */
    public $subcontracted = 0;

    /**
     * @var int|null Subcontractor (thirdparty)
     */
    public $fk_subcontractor;

    /**
     * @var string|null Number of the document of the subcontractor
     */
    public $subcontractor_ref;

    /**
     * @var float|string|null Cost of the subcontracting
     */
    public $subcontractor_cost;

    /**
     * @var bool State chosen (applyState()) until the next save: kept, even when the request is subcontracted at once
     */
    protected bool $stateChosen = false;

    /**
     * @var string|null Order number of the customer (nomeref ID, « Cde » on the invoice)
     */
    public $doc_ref;

    /**
     * @var string|null Purchase order of the customer (customer reference of the invoice)
     */
    public $order_ref;

    /**
     * @var string|null Destination of the transport
     */
    public $destination;

    /**
     * @var int User ID
     */
    public $fk_user_creat;

    /**
     * @var int|null User ID
     */
    public $fk_user_modif;

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db)
    {
        // The column of done shows both pictos in the list: titled for both there
        if (strpos($_SERVER['PHP_SELF'] ?? '', 'saturne_list.php') !== false) {
            $this->fields['done']['label'] = 'TmdFollowUp';
            $this->fields['done']['help']  = 'TmdFollowUpHelp';
        }

        parent::__construct($db, $this->module, $this->element);
    }

    /**
     * Load the values of a row (fetch, each row of the list): the picto follows the category of the request (banner,
     * link, tooltip)
     *
     * @param  object $obj Row of the database
     * @return void
     */
    public function setVarsFromFetchObj(&$obj)
    {
        parent::setVarsFromFetchObj($obj);
        $this->picto = self::categoryPicto($this->category);
    }

    /**
     * Picto of a category: the truck for the road and for no category, the plane for the air, the ship for the sea
     *
     * @param  mixed  $category Category of the request
     * @return string           Picto (fontawesome_…), the color of the module
     */
    public static function categoryPicto($category): string
    {
        return 'fontawesome_' . (self::CATEGORY_PICTOS[self::normalizeCategory($category) ?? 'ADR']) . '_fas_#E67E22';
    }

    /**
     * Create object into database: the reference is taken from the numbering module first, the state follows the ticks
     *
     * @param  User     $user      User that creates
     * @param  int<0,1> $noTrigger 0 = launch triggers after, 1 = disable triggers
     * @return int                 Return integer < 0 if KO, ID of created object if OK
     */
    public function create(User $user, int $noTrigger = 0): int
    {
        if (empty($this->ref) || $this->ref == '(PROV)') {
            $this->ref = $this->getNextNumRef();
            if ($this->ref === '') {
                return -1;
            }
        }
        // Not chosen: the one the subject names, else its country (mail received, form left empty, API)
        $this->category = self::normalizeCategory($this->category) ?? self::normalizeCategory(self::categoryFromMail((string) $this->label, ''));
        // By air or by sea: subcontracted, unless the subcontracting is given with it (API), then done by default
        if (self::isSubcontractedCategory($this->category) && empty($this->subcontracted) && empty($this->context['dolitmd_subcontracted_given'])) {
            $this->subcontracted = 1;
        }
        $this->stampFlags($user, null);
        if (empty($this->track_id)) {
            $this->track_id = self::generateTrackId();
        }

        // Made by hand (card, API) with no mail: received today, as the statistics count it, so the filters of the list on
        // the period of reception find it too
        if (empty($this->date_mail)) {
            $this->date_mail = dol_now();
        }

        // Deadline: the date of the mail plus the delay of the setup, 0 = no deadline. Typed by hand (card, API: no mail)
        // afterwards, with a date of reception gone by: from the day it is typed, never late as soon as it is saved
        $delay = getDolGlobalInt('DOLITMD_DELAY_DAYS', 15);
        if (empty($this->date_due) && $delay > 0) {
            $base = is_numeric($this->date_mail) ? (int) $this->date_mail : (int) $this->db->jdate($this->date_mail);
            if (empty($this->message_id)) {
                $base = max($base, dol_now());
            }
            $this->date_due = dol_time_plus_duree($base, $delay, 'd');
        }
        if (!empty($this->subcontracted)) {
            $this->fillSubcontracting();
        }
        // Number of the document and destination: from the subject (« DEMANDE DGD X1671637 PANAMA ») when not given
        $this->fillDocFields();

        $result = parent::create($user, $noTrigger);
        // Created done, subcontracted or erroneous (by air or by sea, received by mail): its ticket is closed at once,
        // without mail, the customer has just written. The core 24 may print warnings on closing (Ticket::listeContact)
        if ($result > 0 && ($this->done || !empty($this->subcontracted) || in_array((int) $this->status, self::STATES_ASIDE, true))) {
            ob_start();
            $this->syncTicket($user, false);
            ob_end_clean();
        }

        return $result;
    }

    /**
     * Category done by the subcontractor (SUBCONTRACTED_CATEGORIES): by air or by sea
     *
     * @param  string|null $category Category of a request
     * @return bool
     */
    public static function isSubcontractedCategory(?string $category): bool
    {
        return in_array(self::normalizeCategory($category), self::SUBCONTRACTED_CATEGORIES, true);
    }

    /**
     * The request is late: not done, nor subcontracted, nor erroneous, its deadline before today
     *
     * @return bool
     */
    public function isLate(): bool
    {
        if (!empty($this->done) || !empty($this->subcontracted) || empty($this->date_due) || in_array((int) $this->status, array_merge([self::STATUS_DELETED], self::STATES_ASIDE), true)) {
            return false;
        }
        $due = is_numeric($this->date_due) ? (int) $this->date_due : (int) $this->db->jdate($this->date_due);

        return $due < dol_get_first_hour(dol_now());
    }

    /**
     * Number of late requests (not done, nor subcontracted, nor erroneous, deadline before today)
     *
     * @return int
     */
    public function countLate(): int
    {
        $obj = $this->db->getRow('SELECT COUNT(rowid) AS nb FROM ' . $this->db->prefix() . $this->table_element
            . ' WHERE entity IN (' . getEntity($this->element) . ') AND status >= 0 AND status NOT IN (' . implode(',', self::STATES_ASIDE) . ') AND done = 0 AND subcontracted = 0 AND date_due IS NOT NULL'
            . " AND date_due < '" . $this->db->idate(dol_get_first_hour(dol_now())) . "'");

        return is_object($obj) ? (int) $obj->nb : 0;
    }

    /**
     * New tracking number: 16 random characters (80 bits), by groups of 4
     *
     * @return string XXXX-XXXX-XXXX-XXXX
     * @throws Exception
     */
    public static function generateTrackId(): string
    {
        $chars = '';
        for ($i = 0; $i < 16; $i++) {
            $chars .= self::TRACK_ID_ALPHABET[random_int(0, 31)];
        }

        return implode('-', str_split($chars, 4));
    }

    /**
     * Tracking number as typed (lower case, spaces, no dashes, O for 0, I or L for 1) in its saved form
     *
     * @param  string $value Number typed
     * @return string        XXXX-XXXX-XXXX-XXXX, empty when it cannot be one
     */
    public static function normalizeTrackId(string $value): string
    {
        $clean = strtr(preg_replace('/[^A-Z0-9]/', '', strtoupper($value)), ['O' => '0', 'I' => '1', 'L' => '1']);
        if (strlen($clean) !== 16 || strspn($clean, self::TRACK_ID_ALPHABET) !== 16) {
            return '';
        }

        return implode('-', str_split($clean, 4));
    }

    /**
     * Tracking number of the request, given now to a request made before the tracking numbers
     *
     * @return string XXXX-XXXX-XXXX-XXXX, empty when it could not be saved
     */
    public function ensureTrackId(): string
    {
        if (!empty($this->track_id) || $this->id <= 0) {
            return (string) $this->track_id;
        }
        for ($try = 0; $try < 3; $try++) {
            $trackId = self::generateTrackId();
            $sql     = 'UPDATE ' . $this->db->prefix() . $this->table_element . " SET track_id = '" . $this->db->escape($trackId) . "'";
            $sql    .= ' WHERE rowid = ' . ((int) $this->id) . ' AND track_id IS NULL';
            if ($this->db->query($sql)) {
                $saved = $this->db->getRow('SELECT track_id FROM ' . $this->db->prefix() . $this->table_element . ' WHERE rowid = ' . ((int) $this->id));
                $this->track_id = is_object($saved) ? (string) $saved->track_id : '';
                return $this->track_id;
            }
        }
        dol_syslog(__METHOD__ . ' no tracking number for ' . $this->ref . ': ' . $this->db->lasterror(), LOG_ERR);

        return '';
    }

    /**
     * Load the request of a tracking number, in the entity of the page; never a deleted one. The number of a request
     * merged into another one gives that one (the link of its mails keeps working)
     *
     * @param  string $trackId Tracking number, as typed
     * @return int             > 0 if found, 0 if not
     */
    public function fetchByTrackId(string $trackId): int
    {
        global $conf;

        $trackId = self::normalizeTrackId($trackId);
        if ($trackId === '') {
            return 0;
        }
        $obj = $this->db->getRow('SELECT rowid, status FROM ' . $this->db->prefix() . $this->table_element . " WHERE track_id = '" . $this->db->escape($trackId) . "'"
            . ' AND entity = ' . ((int) $conf->entity));
        if (!is_object($obj) || $this->fetch((int) $obj->rowid) <= 0) {
            return 0;
        }
        if ((int) $this->status < 0) {
            require_once __DIR__ . '/tmdmerger.class.php';
            $target = TmdMerger::mergedInto($this);
            if ($target <= 0 || $this->fetch($target) <= 0 || (int) $this->status < 0) {
                return 0;
            }
        }

        return 1;
    }

    /**
     * Address of the public page of the request (sent in the mails to the sender)
     *
     * @return string Empty when the request has no tracking number
     */
    public function getPublicUrl(): string
    {
        $trackId = $this->ensureTrackId();
        if ($trackId === '') {
            return '';
        }

        return dol_buildpath('/dolitmd/public/tmd/tracking.php', 2) . '?track_id=' . urlencode($trackId) . '&entity=' . ((int) ($this->entity ?: 1));
    }

    /**
     * Directory of the documents of the request (tab Documents)
     *
     * @return string
     */
    public function getUploadDir(): string
    {
        global $conf;

        $entity = (int) ($this->entity ?: $conf->entity);
        $root   = $conf->dolitmd->multidir_output[$entity] ?? ($conf->dolitmd->dir_output ?? (DOL_DATA_ROOT . ($entity > 1 ? '/' . $entity : '') . '/dolitmd'));

        return $root . '/' . $this->element . '/' . dol_sanitizeFileName($this->ref);
    }

    /**
     * Documents shown on the public page: all the files of the tab Documents, the newest first (never the hidden
     * files, the thumbnails, nor the files renamed .noexe by the upload)
     *
     * @return array<int,array{name:string,size:int,date:int,fullname:string}>
     */
    public function getPublicFiles(): array
    {
        require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';

        $out = [];
        if (empty($this->ref)) {
            return $out;
        }
        foreach (dol_dir_list($this->getUploadDir(), 'files', 0, '', '(\.meta|_preview.*\.png|\.noexe)$', 'date', SORT_DESC, 1) as $file) {
            if ($file['name'][0] === '.') {
                continue;
            }
            $out[] = ['name' => (string) $file['name'], 'size' => (int) $file['size'], 'date' => (int) $file['date'], 'fullname' => (string) $file['fullname']];
        }

        return $out;
    }

    /**
     * What the ticket of the request holds, read on the card: the mail of the request, then the messages of the ticket
     * (answers received, mails sent, notes), the oldest first. Each file of the ticket goes with its message, else with
     * the mail received just before it (the mail handler saves the attachments right after the message), the messages of
     * a request merged into this one included (TmdMerger::merge())
     *
     * @return array<int,array{id:int,code:string,title:string,date:int,message:string,files:array<int,array{name:string,size:int,path:string,fullname:string}>}> Empty without ticket; id: the event of the message, 0 for the mail of the request
     */
    public function getRequestThread(): array
    {
        global $conf, $langs;

        if (empty($this->fk_ticket) || !isModEnabled('ticket')) {
            return [];
        }
        require_once DOL_DOCUMENT_ROOT . '/ticket/class/ticket.class.php';
        require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';

        $ticket = new Ticket($this->db);
        if ($ticket->fetch((int) $this->fk_ticket) <= 0) {
            return [];
        }

        $sender  = (string) ($this->email_from ?: $ticket->origin_email);
        $thread  = [['id' => 0, 'code' => 'dolitmd_request', 'title' => $sender !== '' ? $langs->trans('TmdRequestFrom', $sender) : $langs->trans('TmdRequestContent'), 'date' => (int) ($this->date_mail ?: $ticket->datec), 'message' => (string) $ticket->message, 'files' => []]];
        $created = [(int) $ticket->datec];

        // Label of a message: the subject of the ticket (cut after its first [...]), then who wrote it
        $prefix = trim((string) preg_replace('/(\[[^\]]*\]).*$/', '\1', (string) $ticket->subject));
        $sql    = 'SELECT a.id, a.code, a.label, a.note, a.datep, a.datec, a.fk_user_author FROM ' . $this->db->prefix() . 'actioncomm AS a';
        $sql   .= " WHERE a.elementtype = 'ticket' AND a.fk_element = " . ((int) $ticket->id) . ' AND a.entity IN (' . getEntity('agenda') . ')';
        $sql   .= " AND a.code IN ('TICKET_MSG', 'TICKET_MSG_SENTBYMAIL', 'TICKET_MSG_PRIVATE', 'TICKET_MSG_PRIVATE_SENTBYMAIL')";
        $sql   .= ' ORDER BY a.datep ASC, a.id ASC';
        $resql  = $this->db->query($sql);
        $users  = [];
        while ($resql && ($obj = $this->db->fetch_object($resql))) {
            $title = trim((string) $obj->label);
            if ($prefix !== '' && strpos($title, $prefix) === 0) {
                $title = trim(substr($title, strlen($prefix)));
            }
            if ($title === '') {
                $userId = (int) $obj->fk_user_author;
                if (!isset($users[$userId])) {
                    $author          = new User($this->db);
                    $users[$userId] = $userId > 0 && $author->fetch($userId) > 0 ? $author->getFullName($langs) : '';
                }
                $title = $users[$userId] !== '' ? $langs->trans('TmdThreadMessageBy', $users[$userId]) : $langs->trans('Message');
            }
            $thread[] = ['id' => (int) $obj->id, 'code' => strtolower((string) $obj->code), 'title' => $title, 'date' => (int) $this->db->jdate($obj->datep), 'message' => (string) $obj->note, 'files' => []];
            // Only a mail received brings files the index does not tie to it: a mail sent or a note has its own files
            // indexed, if any. The receipt, created right after the attachments of the request are saved, in the same
            // second, took them
            if ($obj->code === 'TICKET_MSG') {
                $created[count($thread) - 1] = (int) $this->db->jdate($obj->datec);
            }
        }

        // A file goes with its message, known by the index of the files (agenda_id: the attachments of an answer, the
        // files of a message written from the ticket), else with the mail received last before it: the messages are in
        // the order of their mails, a request merged into this one brings messages created before the ones already there
        $baseDir = $conf->ticket->multidir_output[$ticket->entity ?? $conf->entity] ?? $conf->ticket->dir_output;
        $dir     = $baseDir . '/' . dol_sanitizeFileName($ticket->ref);
        $relDir  = trim((string) preg_replace('/^' . preg_quote(DOL_DATA_ROOT, '/') . '/', '', $dir), '/\\');
        $events  = array_flip(array_filter(array_column($thread, 'id')));
        $owners  = [];
        $rows    = $this->db->getRows('SELECT filename, agenda_id FROM ' . $this->db->prefix() . "ecm_files WHERE filepath = '" . $this->db->escape($relDir) . "' AND agenda_id > 0 AND entity IN (" . getEntity('ecmfiles') . ') LIMIT 1000');
        foreach (is_array($rows) ? $rows : [] as $obj) {
            if (isset($events[(int) $obj->agenda_id])) {
                $owners[(string) $obj->filename] = $events[(int) $obj->agenda_id];
            }
        }
        foreach (dol_dir_list($dir, 'files', 0, '', '(\.meta|_preview.*\.png)$', 'date', SORT_ASC, 1) as $file) {
            if ($file['name'][0] === '.') {
                continue;
            }
            $index = $owners[(string) $file['name']] ?? null;
            $best  = PHP_INT_MIN;
            foreach ($index === null ? $created : [] as $i => $date) {
                if ($date <= (int) $file['date'] && $date >= $best) {
                    $index = $i;
                    $best  = $date;
                }
            }
            $index = $index ?? 0;
            $thread[$index]['files'][] = ['name' => (string) $file['name'], 'size' => (int) $file['size'], 'path' => dol_sanitizeFileName($ticket->ref) . '/' . $file['name'], 'fullname' => (string) $file['fullname']];
        }

        return $thread;
    }

    /**
     * The attachments of a message of the thread of the request (getRequestThread())
     *
     * @param  int   $eventId Event of the message, 0 for the mail of the request
     * @return array<int,array{name:string,size:int,path:string,fullname:string}>
     */
    public function getRequestFiles(int $eventId): array
    {
        foreach ($this->getRequestThread() as $item) {
            if ((int) $item['id'] === $eventId) {
                return $item['files'];
            }
        }

        return [];
    }

    /**
     * The attachments of a message of the thread of the request in one ZIP archive, to download them at once
     *
     * @param  string $zipPath File of the archive, replaced
     * @param  int    $eventId Event of the message, 0 for the mail of the request
     * @return int             Files put in the archive, < 0 if KO (error in $this->error)
     */
    public function zipRequestFiles(string $zipPath, int $eventId): int
    {
        if (!class_exists('ZipArchive')) {
            $this->error = 'ZipArchive missing';
            return -1;
        }
        dol_delete_file($zipPath);
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error = 'Cannot create ' . basename($zipPath);
            return -1;
        }
        $added = 0;
        foreach ($this->getRequestFiles($eventId) as $file) {
            // Names are unique: the files of a ticket are in one directory
            if (is_file($file['fullname']) && $zip->addFile($file['fullname'], $file['name'])) {
                $added++;
            }
        }
        if (!$zip->close()) {
            $this->error = 'Cannot write ' . basename($zipPath);
            return -1;
        }

        return $added;
    }

    /**
     * Under the banner of the tab Documents (saturne_document.php): its files are seen by the customer, and the ones
     * whose name does not match the nomeref ID of the request (getMismatchedDocuments())
     *
     * @param  int    $id Id of the request
     * @return string
     */
    public function getMoreHtmlRef(int $id): string
    {
        global $langs;

        if (strpos($_SERVER['PHP_SELF'] ?? '', 'saturne_document.php') === false || $this->id <= 0) {
            return '';
        }
        $langs->load('dolitmd@dolitmd');
        require_once __DIR__ . '/../lib/dolitmd.lib.php';

        $out = '';
        $url = $this->getPublicUrl();
        if ($url !== '') {
            $out .= '<div class="dolitmd-documents-notice"><i class="fas fa-globe pictofixedwidth"></i>' . $langs->trans('TmdPublicDocumentsNotice')
                . ' <a href="' . dol_escape_htmltag($url) . '" target="_blank" rel="noopener">' . $langs->trans('TmdPublicOpen') . '</a></div>';
        }
        // A document just added with the nomeref ID of another request, or of another site of the customer
        foreach ($this->getMismatchedDocuments() as $fileName) {
            $out .= dolitmd_document_mismatch_html($this, $fileName);
        }

        return $out;
    }

    /**
     * Update object into database: the state follows the ticks
     *
     * @param  User     $user      User that modifies
     * @param  int<0,1> $noTrigger 0 = launch triggers after, 1 = disable triggers
     * @return int                 Return integer < 0 if KO, > 0 if OK
     */
    public function update(User $user, int $noTrigger = 0): int
    {
        $before = null;
        if ($this->id > 0) {
            $before = $this->db->getRow('SELECT done, subcontracted, status, date_done FROM ' . $this->db->prefix() . $this->table_element . ' WHERE rowid = ' . ((int) $this->id));
        }
        $this->stampFlags($user, is_object($before) ? $before : null);
        // The empty choice of the select of the card is « 0 »
        $this->category = self::normalizeCategory($this->category);
        // Subcontracted now: the subcontractor and the cost of the last request subcontracted, when none is given
        if (!empty($this->subcontracted) && is_object($before) && empty($before->subcontracted)) {
            $this->fillSubcontracting();
        }
        // Number of the document and destination still empty: from the name of the document (just taken), the subject
        $this->fillDocFields();

        $result = parent::update($user, $noTrigger);
        // Done, subcontracted, erroneous now or not any more: the ticket follows (closed as solved, cancelled, opened
        // again). The invoice leaves it as it is. Never a mail: the mail « request done » leaves from the button of the
        // card only (TmdMailer::sendCardMail()), once read again
        $aside = static function ($status): int {
            return in_array((int) $status, self::STATES_ASIDE, true) ? (int) $status : self::STATUS_PENDING;
        };
        if ($result > 0 && is_object($before) && ((int) $before->done !== (int) $this->done || (int) $before->subcontracted !== (int) $this->subcontracted || $aside($before->status) !== $aside($this->status))) {
            $this->syncTicket($user);
        }

        return $result;
    }

    /**
     * Delete the request (soft by default): its ticket is cancelled, without mail, as the one of an erroneous request
     *
     * @param  User     $user       User deleting
     * @param  int<0,1> $noTrigger  0 = launch triggers after, 1 = disable triggers
     * @param  bool     $softDelete True = status deleted (-1), false = row deleted
     * @return int                  Return integer < 0 if KO, > 0 if OK
     */
    public function delete(User $user, int $noTrigger = 0, bool $softDelete = true): int
    {
        $result = parent::delete($user, $noTrigger, $softDelete);
        // A request merged into another one: TmdMerger::merge() gives its ticket to the request kept, or cancels it
        // itself after a note
        if ($result > 0 && empty($this->context['dolitmd_merge'])) {
            $this->status = self::STATUS_DELETED;
            // The card and the list delete through the core, then redirect: closing the ticket prints warnings of the
            // core 24 (Ticket::listeContact), never before the redirect
            ob_start();
            $this->syncTicket($user);
            ob_end_clean();
        }

        return $result;
    }

    /**
     * The ticket of the request follows it: closed as solved when the request is done or subcontracted (the
     * subcontractor answers the customer, the mailbox TMD in copy: nothing left to do here; its answer still lands in
     * the thread), cancelled when it is erroneous or deleted, opened again when it is pending again (as the button
     * « Reopen » of the ticket: assigned when it has someone, else not read). A ticket already closed or cancelled
     * stays so
     *
     * @param  User $user User changing the request
     * @param  bool $mail False: closed or cancelled without the mails of the module Ticket (request just created)
     * @return void
     */
    protected function syncTicket(User $user, bool $mail = true): void
    {
        if (empty($this->fk_ticket) || !isModEnabled('ticket')) {
            return;
        }
        require_once DOL_DOCUMENT_ROOT . '/ticket/class/ticket.class.php';

        $ticket = new Ticket($this->db);
        if ($ticket->fetch((int) $this->fk_ticket) <= 0) {
            return;
        }
        $cancel = in_array((int) $this->status, [self::STATUS_ERRONEOUS, self::STATUS_DELETED], true);
        if ($cancel || $this->done || !empty($this->subcontracted)) {
            // Closing sends the mails of the module Ticket (from the sender of DoliTMD), unless they are not wanted
            if (!$mail) {
                $ticket->context['disableticketemail'] = 1;
            }
            require_once __DIR__ . '/tmdmailer.class.php';
            $result = TmdMailer::withTicketSender(static function () use ($ticket, $user, $cancel) {
                return $ticket->close($user, $cancel ? 1 : 0);
            });
        } elseif (in_array((int) $ticket->status, [Ticket::STATUS_CLOSED, Ticket::STATUS_CANCELED], true)) {
            $result = $ticket->setStatut($ticket->fk_user_assign > 0 ? Ticket::STATUS_ASSIGNED : Ticket::STATUS_NOT_READ, null, '', 'TICKET_MODIFY');
        } else {
            return;
        }
        if ($result < 0) {
            dol_syslog(__METHOD__ . ' ticket ' . $ticket->id . ' of request ' . $this->ref . ' not changed: ' . $ticket->error, LOG_WARNING);
        }
    }

    /**
     * Tick or untick done or subcontracted, then save (invoiced is read on the invoice, never ticked). Subcontracted
     * ticked: done too, by default (stampFlags()); unticked, done stays as it is
     *
     * @param  User   $user  User ticking
     * @param  string $field done or subcontracted
     * @param  int    $value 1 ticked, 0 not ticked
     * @return int           Return integer < 0 if KO, > 0 if OK
     */
    public function setFlag(User $user, string $field, int $value): int
    {
        if (!in_array($field, ['done', 'subcontracted'], true)) {
            $this->error = 'BadField';
            return -1;
        }
        $this->$field = $value ? 1 : 0;

        $result = $this->update($user);
        if ($result > 0) {
            $this->call_trigger(strtoupper($this->element) . '_' . strtoupper($field) . ($value ? '' : '_CANCEL'), $user);
        }

        return $result;
    }

    /**
     * Mail « request done » sent: the request is done by the one who sent it, whoever ticked done before (the person
     * the ticket is assigned to, someone in the list). Not done yet: done now (its date, its ticket closed); already
     * done: only who did it changes, its date is kept (the delays of the request do not move)
     *
     * @param  User $user User who sent the mail « request done »
     * @return int        Return integer < 0 if KO, > 0 if OK
     */
    public function setDoneBy(User $user): int
    {
        if (empty($this->done)) {
            return $this->setFlag($user, 'done', 1);
        }
        if ($user->id <= 0 || (int) $this->fk_user_done === (int) $user->id) {
            return 1;
        }
        // Done stays ticked: stampFlags() keeps the one given here
        $this->fk_user_done = $user->id;

        return $this->update($user);
    }

    /**
     * A category of self::CATEGORIES, whatever its case, else null (empty, « 0 » of the select of the card, unknown)
     *
     * @param  mixed       $value Value given
     * @return string|null        ADR, IATA, IMDG or null
     */
    public static function normalizeCategory($value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return in_array($value, self::CATEGORIES, true) ? $value : null;
    }

    /**
     * Category named by a text (the subject of the mail): ADR, IATA or IMDG, or the words air and sea in French. Several
     * named: the first one in the text
     *
     * @param  string               $text     Text read
     * @param  array<string,string> $patterns Words of each category (self::CATEGORY_PATTERNS, CATEGORY_BODY_PATTERNS)
     * @return string                         Category, empty when the text names none
     */
    public static function categoryFromText(string $text, array $patterns = self::CATEGORY_PATTERNS): string
    {
        $category = '';
        $first    = PHP_INT_MAX;
        foreach ($patterns as $key => $pattern) {
            if (preg_match('/' . $pattern . '/iu', $text, $matches, PREG_OFFSET_CAPTURE) && $matches[0][1] < $first) {
                $first    = $matches[0][1];
                $category = $key;
            }
        }

        return $category;
    }

    /**
     * Category named by a mail: its subject first, else its text (the words of the sender, not the mails it answers:
     * a new request written as an answer to the previous one would take its category). A forwarded mail: the mail
     * forwarded too, the request is there. None named: the country of the shipment (categoryFromCountry())
     *
     * @param  string $subject Subject of the mail
     * @param  string $body    Text of the mail
     * @return string          Category, empty when the mail names none
     */
    public static function categoryFromMail(string $subject, string $body): string
    {
        $category = self::categoryFromText($subject);
        if ($category !== '') {
            return $category;
        }
        [$own, $quoted] = self::splitQuotedText($body);
        $forwarded      = $quoted !== '' && preg_match('/^\s*(?:TR|FW|FWD|WG)\s*:/i', $subject);
        $category       = self::categoryFromText($own, self::CATEGORY_BODY_PATTERNS);
        if ($category === '' && $forwarded) {
            $category = self::categoryFromText($quoted, self::CATEGORY_BODY_PATTERNS);
        }

        return $category !== '' ? $category : self::categoryFromCountry($subject, $own . ($forwarded ? "\n" . $quoted : ''));
    }

    /**
     * Category given by the country of the shipment: outside Europe the road cannot go, it is not ADR but the air
     * (IATA) most of the time; a shipment by sea names its ship, read before (categoryFromText()). The countries named
     * by the title (subject of the mail, name of a document), else by the text. A title naming only countries of
     * Europe decides alone: nothing, the road or not, the text is not read (the address in a signature)
     *
     * @param  string $title Subject of the mail, name of a document
     * @param  string $text  Text of the mail (the words of the sender)
     * @return string        IATA, empty when no country outside Europe is named
     */
    public static function categoryFromCountry(string $title, string $text = ''): string
    {
        $countries = self::countriesNamed($title, true);
        if (empty($countries)) {
            $countries = self::countriesNamed($text);
        }

        return empty(array_diff($countries, self::EUROPE_COUNTRIES)) ? '' : 'IATA';
    }

    /**
     * Countries named by a text: their names in French and in English (dictionary of the countries of Dolibarr) and
     * COUNTRY_ALIASES, whatever the case and the accents, whole words only. The text of a mail: without the names of
     * COUNTRY_NAMES_TITLE_ONLY
     *
     * @param  string   $text  Text read
     * @param  bool     $title True for a subject or the name of a document
     * @return string[]        Codes of the countries named (ZZ: a part of the world outside Europe)
     */
    public static function countriesNamed(string $text, bool $title = false): array
    {
        $haystack = ' ' . self::normalizeCountryName($text) . ' ';
        if (trim($haystack) === '') {
            return [];
        }
        $codes = [];
        foreach (self::countryNames() as $name => $code) {
            if (($title || !in_array($name, self::COUNTRY_NAMES_TITLE_ONLY, true)) && strpos($haystack, ' ' . $name . ' ') !== false) {
                $codes[$code] = $code;
            }
        }

        return array_values($codes);
    }

    /**
     * Names of the countries, normalized (normalizeCountryName()), with their code: the dictionary of Dolibarr in
     * French and in English, then COUNTRY_ALIASES
     *
     * @return array<string,string> Code by name
     */
    protected static function countryNames(): array
    {
        global $conf;

        static $names = null;
        if ($names !== null) {
            return $names;
        }
        $names = [];
        foreach (['en_US', 'fr_FR'] as $lang) {
            $dictionary = new Translate('', $conf);
            $dictionary->setDefaultLang($lang);
            $dictionary->load('dict');
            foreach ($dictionary->tab_translate as $key => $label) {
                if (preg_match('/^Country([A-Z]{2})$/', $key, $matches) && ($name = self::normalizeCountryName((string) $label)) !== '') {
                    $names[$name] = $matches[1];
                }
            }
        }
        foreach (self::COUNTRY_ALIASES as $alias => $code) {
            $names[self::normalizeCountryName($alias)] = $code;
        }

        return $names;
    }

    /**
     * Text without HTML, accents and punctuation, in upper case, words separated by a space: « Etats-Unis » and
     * « ÉTATS UNIS » are the same
     *
     * @param  string $text Text
     * @return string       Normalized text
     */
    protected static function normalizeCountryName(string $text): string
    {
        $text = strtoupper(dol_string_unaccent(dol_string_nohtmltag($text, 0, 'UTF-8')));

        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', $text));
    }

    /**
     * Text of a mail cut in two: the words of the sender, then from its signature (« -- ») or the first mail quoted
     * (lines « > », « De : … Envoyé : … » of Outlook, « Le … a écrit : », « ----- Message d'origine ----- », line of
     * underscores)
     *
     * @param  string   $text Text of the mail
     * @return string[]       [words of the sender, the rest]
     */
    public static function splitQuotedText(string $text): array
    {
        $text    = str_replace(["\r\n", "\r"], "\n", $text);
        $pattern = '/^[ \t]*(?:>|--[ \t]*$|-{2,}[ \t]*(?:Original Message|Message d.origine|Forwarded message|Message transf)'
            . '|_{10,}[ \t]*$|(?:De|From)[ \t]*:[^\n]*\n(?:[^\n]*\n){0,3}?[ \t]*(?:Envoy|Sent|Date)[^\n:]{0,4}:'
            . '|(?:Le|On)[ \t][^\n]{5,250}(?:\n[^\n]{0,120})?(?:a [ée]crit|wrote)[ \t]*:)/imu';
        if (preg_match($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [substr($text, 0, $matches[0][1]), substr($text, $matches[0][1])];
        }

        return [$text, ''];
    }

    /**
     * Requests without category: the one their mail names, subject then text, else its country (requests made before
     * the categories or before a rule: at the activation of the module and by the scheduled job). Never a trigger:
     * nothing else than the category changes
     *
     * @return int Requests given a category
     */
    public function fillMissingCategories(): int
    {
        $p      = $this->db->prefix();
        $ticket = isModEnabled('ticket');
        $rows   = $this->db->getRows('SELECT t.rowid, t.label' . ($ticket ? ', tk.message' : '') . ' FROM ' . $p . $this->table_element . ' AS t'
            . ($ticket ? ' LEFT JOIN ' . $p . 'ticket AS tk ON tk.rowid = t.fk_ticket' : '')
            . " WHERE (t.category IS NULL OR t.category = '') AND t.label IS NOT NULL LIMIT 100000");
        $filled = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $category = self::categoryFromMail((string) $row->label, (string) ($row->message ?? ''));
            if ($category !== '' && $this->db->query('UPDATE ' . $this->db->prefix() . $this->table_element . " SET category = '" . $this->db->escape($category) . "' WHERE rowid = " . ((int) $row->rowid))) {
                $filled++;
            }
        }

        return $filled;
    }

    /**
     * First letters of a nomeref ID: X generic, A ADR / ADN, R RID, M IMDG, I IATA, O OACI, U UN number, C customer,
     * P product, S substance, D waste, N not regulated, E exempted, T temporary, H history, G generic (N.O.S.)
     */
    public const SOFTWARE_REF_PREFIXES = 'XARMIOUCPSDNETHG';

    /**
     * nomeref ID in the name of a document: one of the first letters of SOFTWARE_REF_PREFIXES, maybe a second letter,
     * then 5 digits or more (« PB ADR FRANCE X1640869.pdf » → X1640869, « PB8 ADR ESPAGNE E0289516.pdf » → E0289516,
     * « PB8 ADR FRANCE EV00001658.pdf » → EV00001658). A UN number (UN1203) has 4 digits only: never taken
     *
     * @param  string $fileName Name of the file
     * @return string           ID in upper case, empty when the name has none
     */
    public static function softwareIdFromFileName(string $fileName): string
    {
        return self::softwareRefParts(pathinfo($fileName, PATHINFO_FILENAME))['id'];
    }

    /**
     * Prefix and number of a nomeref ID, or of the name of a document without its extension: the first word (the site
     * of the customer, « PB2 ») and the ID (softwareIdFromFileName(), « X1667682 »). No prefix when the first word is
     * the ID itself (« EV00001672 », « X1667682 ADR.pdf »)
     *
     * @param  string $text nomeref ID, or name of a file without its extension
     * @return array{prefix:string,id:string} In upper case, empty when absent
     */
    public static function softwareRefParts(string $text): array
    {
        $pattern = '/(?<![A-Za-z0-9])[' . self::SOFTWARE_REF_PREFIXES . '][A-Z]?\d{5,}(?![0-9])/i';
        $text    = trim((string) preg_replace('/[\s_]+/u', ' ', $text));
        $id      = preg_match($pattern, $text, $matches) ? strtoupper($matches[0]) : '';
        $first   = explode(' ', $text)[0];

        return ['prefix' => $first !== '' && strcasecmp($first, $id) !== 0 ? dol_strtoupper($first) : '', 'id' => $id];
    }

    /**
     * The name of a document with a nomeref ID does not match the nomeref ID of the request: another prefix (first
     * word: « SITE-A ADR … » for « SITE-B ADR … ») or another number. Never when the request has no nomeref ID, nor for
     * a name without one; a prefix or a number missing on one side is not compared
     *
     * @param  string $softwareRef nomeref ID of the request
     * @param  string $fileName    Name of the file
     * @return bool
     */
    public static function documentMismatchesSoftwareRef(string $softwareRef, string $fileName): bool
    {
        $document = self::softwareRefParts(pathinfo($fileName, PATHINFO_FILENAME));
        if (trim($softwareRef) === '' || $document['id'] === '') {
            return false;
        }
        $request = self::softwareRefParts($softwareRef);

        return ($request['id'] !== '' && $request['id'] !== $document['id'])
            || ($request['prefix'] !== '' && $document['prefix'] !== '' && $request['prefix'] !== $document['prefix']);
    }

    /**
     * Documents of the tab Documents whose name does not match the nomeref ID of the request
     * (documentMismatchesSoftwareRef()): warned on the card, the tab Documents and the mail to the customer, never
     * refused (another name may be wanted)
     *
     * @return string[] Names of the files
     */
    public function getMismatchedDocuments(): array
    {
        $names = [];
        if ((int) $this->status === self::STATUS_DELETED) {
            return $names;
        }
        foreach ($this->getPublicFiles() as $file) {
            if (self::documentMismatchesSoftwareRef((string) $this->software_ref, $file['name'])) {
                $names[] = $file['name'];
            }
        }

        return $names;
    }

    /**
     * nomeref ID of a request taken from a document: the whole name of the file without its extension, when it has a
     * nomeref ID (softwareIdFromFileName()): « PB2 ADR BULGARIE X1667682.pdf » → PB2 ADR BULGARIE X1667682
     *
     * @param  string $fileName Name of the file
     * @return string           Name of the file without extension, empty when the name has no nomeref ID
     */
    public static function softwareRefFromFileName(string $fileName): string
    {
        if (self::softwareIdFromFileName($fileName) === '') {
            return '';
        }

        return dol_trunc(trim((string) preg_replace('/\s+/u', ' ', pathinfo($fileName, PATHINFO_FILENAME))), 128, 'right', 'UTF-8', 1);
    }

    /**
     * nomeref ID given by the previous rule (the ID alone, « EV00001672 »): replaced by the name of its document
     *
     * @param  string $softwareRef nomeref ID of a request
     * @return bool
     */
    protected static function isBareSoftwareId(string $softwareRef): bool
    {
        return (bool) preg_match('/^[' . self::SOFTWARE_REF_PREFIXES . '][A-Z]?\d{5,}$/i', trim($softwareRef));
    }

    /**
     * A document with a nomeref ID added to the request (tab Documents): its name fills the nomeref ID of the request
     * when it has none, or the ID alone of this document (previous rule), and its category (ADR, IATA, IMDG named in the
     * name) when it has none. An ID or a category already given is never changed
     *
     * @param  User   $user     User adding the document
     * @param  string $fileName Name of the file
     * @return bool             ID or category filled
     */
    public function fillSoftwareRefFromFile(User $user, string $fileName): bool
    {
        $softwareRef = self::softwareRefFromFileName($fileName);
        if ($this->id <= 0 || $softwareRef === '' || (int) $this->status === self::STATUS_DELETED) {
            return false;
        }
        $changed = false;
        $current = trim((string) $this->software_ref);
        if ($current === '' || (strcasecmp($current, self::softwareIdFromFileName($fileName)) === 0 && $current !== $softwareRef)) {
            $this->software_ref = $softwareRef;
            $changed            = true;
        }
        if (self::normalizeCategory($this->category) === null) {
            $name     = str_replace(['_', '-', '.'], ' ', pathinfo($fileName, PATHINFO_FILENAME));
            $category = self::categoryFromText($name) ?: self::categoryFromCountry($name);
            if ($category !== '') {
                $this->category = $category;
                $changed        = true;
            }
        }

        return $changed && $this->update($user) > 0;
    }

    /**
     * Request without nomeref ID or without category (or with the ID alone of the previous rule): taken from the
     * documents already in its tab Documents, the oldest document with a nomeref ID first. Without the trigger of the
     * document (added before this was done, or by another way than the tab): at the display of the card and by the
     * scheduled job
     *
     * @param  User $user User filling
     * @return bool       ID or category filled
     */
    public function fillSoftwareRefFromDocuments(User $user): bool
    {
        $softwareRef = trim((string) $this->software_ref);
        $complete    = $softwareRef !== '' && !self::isBareSoftwareId($softwareRef) && self::normalizeCategory($this->category) !== null;
        if ($this->id <= 0 || $complete || (int) $this->status === self::STATUS_DELETED) {
            return false;
        }
        $files = $this->getPublicFiles();
        usort($files, static function ($a, $b) {
            return $a['date'] <=> $b['date'];
        });
        foreach ($files as $file) {
            if (self::softwareIdFromFileName($file['name']) !== '') {
                return $this->fillSoftwareRefFromFile($user, $file['name']);
            }
        }

        return false;
    }

    /**
     * Requests still without nomeref ID or without category (or with the ID alone of the previous rule): taken from
     * the documents already in their tab Documents, the oldest document with a nomeref ID first (the documents added
     * before this was done, or by another way than the tab)
     *
     * @param  User $user  User of the scheduled job
     * @param  int  $limit Requests looked at, at most
     * @return int         Requests filled
     */
    public function fillMissingSoftwareRefs(User $user, int $limit = 200): int
    {
        $rows = $this->db->getRows('SELECT rowid FROM ' . $this->db->prefix() . $this->table_element . ' WHERE entity IN (' . getEntity($this->element) . ')'
            . ' AND status <> ' . self::STATUS_DELETED . " AND (software_ref IS NULL OR software_ref = '' OR category IS NULL OR category = ''"
            . " OR (CHAR_LENGTH(software_ref) <= 16 AND software_ref NOT LIKE '% %')) ORDER BY rowid DESC LIMIT " . max(1, $limit));
        $filled = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $tmd = new self($this->db);
            if ($tmd->fetch((int) $row->rowid) > 0 && $tmd->fillSoftwareRefFromDocuments($user)) {
                $filled++;
            }
        }

        return $filled;
    }

    /**
     * Destination named by a text (name of a document, subject): the country named first, as the dictionary of Dolibarr
     * names it in the language of the user (« PB2 ADR BULGARIE X1667682 » → Bulgarie). A part of the world (« Asie »)
     * is not one
     *
     * @param  string $text Text read
     * @return string       Name of the country, empty when none
     */
    public static function destinationFromText(string $text): string
    {
        global $langs;

        $haystack = ' ' . self::normalizeCountryName($text) . ' ';
        if (trim($haystack) === '') {
            return '';
        }
        $found = null;
        foreach (self::countryNames() as $name => $code) {
            $position = strpos($haystack, ' ' . $name . ' ');
            if ($code === 'ZZ' || $position === false) {
                continue;
            }
            // The first one named; at the same place, the longest name (« Guinée équatoriale », not « Guinée »)
            if ($found === null || $position < $found[0] || ($position === $found[0] && strlen($name) > $found[1])) {
                $found = [$position, strlen($name), $code];
            }
        }
        if ($found === null) {
            return '';
        }
        $langs->load('dict');
        $label = $langs->transnoentitiesnoconv('Country' . $found[2]);

        return $label !== 'Country' . $found[2] ? $label : $found[2];
    }

    /**
     * Number of the document and destination of the request, when it has none: read from the name of its document
     * (nomeref ID), else from its subject. Not saved
     *
     * @return bool One of them filled
     */
    public function fillDocFields(): bool
    {
        $changed = false;
        foreach ([(string) $this->software_ref, (string) $this->label] as $text) {
            if (trim((string) $this->doc_ref) === '') {
                $docRef = self::softwareRefParts($text)['id'];
                if ($docRef !== '') {
                    $this->doc_ref = dol_trunc($docRef, 32, 'right', 'UTF-8', 1);
                    $changed       = true;
                }
            }
            if (trim((string) $this->destination) === '') {
                $destination = self::destinationFromText($text);
                if ($destination !== '') {
                    $this->destination = dol_trunc($destination, 128, 'right', 'UTF-8', 1);
                    $changed           = true;
                }
            }
        }

        return $changed;
    }

    /**
     * Requests without number of document or without destination: read from the name of their document or from
     * their subject (fillDocFields()), saved without trigger. By the activation of the module and the scheduled job
     *
     * @param  int $limit Requests looked at, at most
     * @return int        Requests filled
     */
    public function fillMissingDocRefs(int $limit = 1000): int
    {
        $rows = $this->db->getRows('SELECT rowid, software_ref, label, doc_ref, destination FROM ' . $this->db->prefix() . $this->table_element . ' WHERE entity IN (' . getEntity($this->element) . ')'
            . " AND status <> " . self::STATUS_DELETED . " AND (doc_ref IS NULL OR doc_ref = '' OR destination IS NULL OR destination = '')"
            . " AND ((software_ref IS NOT NULL AND software_ref <> '') OR (label IS NOT NULL AND label <> '')) ORDER BY rowid DESC LIMIT " . max(1, $limit));
        $filled = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $tmd               = new self($this->db);
            $tmd->software_ref = $row->software_ref;
            $tmd->label        = $row->label;
            $tmd->doc_ref      = $row->doc_ref;
            $tmd->destination  = $row->destination;
            if (!$tmd->fillDocFields()) {
                continue;
            }
            $sql = 'UPDATE ' . $this->db->prefix() . $this->table_element . " SET doc_ref = '" . $this->db->escape((string) $tmd->doc_ref) . "'"
                . ", destination = '" . $this->db->escape((string) $tmd->destination) . "' WHERE rowid = " . ((int) $row->rowid);
            // An empty one stays empty (NULL)
            $sql = str_replace(["doc_ref = ''", "destination = ''"], ['doc_ref = NULL', 'destination = NULL'], $sql);
            if ($this->db->query($sql)) {
                $filled++;
            }
        }

        return $filled;
    }

    /**
     * Choose the state, then save: done follows (pending or erroneous = not done, done = done); subcontracted and the
     * invoice stay as they are
     *
     * @param  User $user  User choosing
     * @param  int  $state A key of self::STATE_LABELS
     * @return int         Return integer < 0 if KO, > 0 if OK
     */
    public function setState(User $user, int $state): int
    {
        if (!$this->applyState($state)) {
            $this->error = 'BadState';
            return -1;
        }

        return $this->update($user);
    }

    /**
     * Give the request a state, not saved: its tick done, and the state itself (pending and erroneous are not done)
     *
     * @param  int  $state A key of self::STATE_LABELS
     * @return bool        False when the state is not one
     */
    public function applyState(int $state): bool
    {
        if (!array_key_exists($state, self::STATE_LABELS)) {
            return false;
        }
        $this->done        = $state === self::STATUS_DONE ? 1 : 0;
        $this->stateChosen = true;
        if ((int) $this->status !== self::STATUS_DELETED) {
            $this->status = $state;
        }

        return true;
    }

    /**
     * The request is in this state, ticks included
     *
     * @param  int  $state A key of self::STATE_LABELS
     * @return bool
     */
    public function hasState(int $state): bool
    {
        return array_key_exists($state, self::STATE_LABELS) && (int) $this->status === $state
            && (int) $this->done === ($state === self::STATUS_DONE ? 1 : 0);
    }

    /**
     * Subcontracted without subcontractor nor cost: those of the last request subcontracted (the same subcontractor most
     * of the time), not saved
     *
     * @return void
     */
    protected function fillSubcontracting(): void
    {
        if (!empty($this->fk_subcontractor) && $this->subcontractor_cost !== null && $this->subcontractor_cost !== '') {
            return;
        }
        $last = $this->db->getRow('SELECT fk_subcontractor, subcontractor_cost FROM ' . $this->db->prefix() . $this->table_element
            . ' WHERE entity IN (' . getEntity($this->element) . ') AND subcontracted = 1 AND fk_subcontractor > 0 AND rowid <> ' . ((int) $this->id)
            . ' ORDER BY tms DESC, rowid DESC');
        if (!is_object($last)) {
            return;
        }
        if (empty($this->fk_subcontractor)) {
            $this->fk_subcontractor = (int) $last->fk_subcontractor;
        }
        if (($this->subcontractor_cost === null || $this->subcontractor_cost === '') && $last->subcontractor_cost !== null) {
            $this->subcontractor_cost = (float) $last->subcontractor_cost;
        }
    }

    /**
     * Invoicing of the requests read again on their invoice: the only way it changes (the invoice made by « Create the
     * invoices », validated, paid, reopened, abandoned, deleted). Called by the triggers of the invoices, and before the
     * list, the card, the statistics, the API and the scheduled job read it (an invoice changed without trigger).
     * The date is the one of the invoice, the user the one who validated it. A request whose invoice is gone loses it
     * (it may be invoiced again); a legacy one (ticked by hand, no invoice) is left as it is
     *
     * @param  DoliDB $db        Database handler
     * @param  int    $invoiceId Only the requests of this invoice, 0 = all of them
     * @return int               Requests changed, < 0 on error
     */
    public static function refreshInvoiceStates(DoliDB $db, int $invoiceId = 0): int
    {
        require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';

        $p     = $db->prefix();
        $sql   = 'SELECT t.rowid, t.invoiced, t.date_invoiced, t.fk_user_invoiced, f.rowid AS invoice_id, f.fk_statut AS invoice_status, f.datef, f.fk_user_valid'
            . ' FROM ' . $p . 'dolitmd_tmd AS t LEFT JOIN ' . $p . 'facture AS f ON f.rowid = t.fk_facture'
            . ' WHERE t.fk_facture > 0' . ($invoiceId > 0 ? ' AND t.fk_facture = ' . $invoiceId : '');
        $resql = $db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
            return -1;
        }
        $changes = [];
        while ($obj = $db->fetch_object($resql)) {
            $state = self::invoiceStateOf($obj->invoice_id === null ? null : (int) $obj->invoice_status);
            $date  = in_array($state, self::INVOICES_BILLED, true) ? (int) $db->jdate($obj->datef) : 0;
            $by    = in_array($state, self::INVOICES_BILLED, true) ? (int) $obj->fk_user_valid : 0;
            if ($obj->invoice_id === null || $state !== (int) $obj->invoiced || $date !== (int) $db->jdate($obj->date_invoiced) || $by !== (int) $obj->fk_user_invoiced) {
                $changes[(int) $obj->rowid] = 'invoiced = ' . $state . ', date_invoiced = ' . ($date > 0 ? "'" . $db->idate($date) . "'" : 'NULL')
                    . ', fk_user_invoiced = ' . ($by > 0 ? $by : 'NULL') . ($obj->invoice_id === null ? ', fk_facture = NULL' : '');
            }
        }
        $db->free($resql);
        foreach ($changes as $id => $set) {
            if (!$db->query('UPDATE ' . $p . 'dolitmd_tmd SET ' . $set . ' WHERE rowid = ' . $id)) {
                dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
                return -1;
            }
        }

        return count($changes);
    }

    /**
     * Invoicing state of an invoice status: draft, issued (validated, partly paid included), paid (closed, partly paid
     * included), none (abandoned, or no invoice)
     *
     * @param  int|null $invoiceStatus Status of the invoice, null when there is none
     * @return int                     A key of self::INVOICE_LABELS
     */
    public static function invoiceStateOf(?int $invoiceStatus): int
    {
        switch ($invoiceStatus) {
            case Facture::STATUS_DRAFT:
                return self::INVOICE_DRAFT;
            case Facture::STATUS_VALIDATED:
                return self::INVOICE_ISSUED;
            case Facture::STATUS_CLOSED:
                return self::INVOICE_PAID;
            default:
                return self::INVOICE_NONE;
        }
    }

    /**
     * The request is invoiced: its invoice issued or paid, or ticked by hand before (legacy)
     *
     * @return bool
     */
    public function isBilled(): bool
    {
        return in_array((int) $this->invoiced, self::INVOICES_BILLED, true);
    }

    /**
     * The request may be invoiced by « Create the invoices »: alive, not erroneous, with a thirdparty, without invoice
     * alive (none, or abandoned), never invoiced by hand before
     *
     * @return string Translation key of why not, empty when it may
     */
    public function whyNotInvoiceable(): string
    {
        if ((int) $this->status === self::STATUS_ERRONEOUS) {
            return 'TmdInvoiceErroneous';
        }
        if ((int) $this->invoiced !== self::INVOICE_NONE) {
            return 'TmdInvoiceAlready';
        }
        if (empty($this->fk_soc)) {
            return 'TmdInvoiceNoThirdparty';
        }

        return '';
    }

    /**
     * The thirdparty of the sender, found or just created: on this request and on the other ones of the same address
     * still without thirdparty, and on their tickets
     *
     * @param  User  $user      User linking
     * @param  int   $socId     Thirdparty
     * @param  int   $contactId Contact with the address, 0 when none
     * @return int[]|false      Ids of the requests linked, false on error
     */
    public function linkSenderThirdparty(User $user, int $socId, int $contactId = 0)
    {
        $p     = $this->db->prefix();
        $email = strtolower(trim((string) $this->email_from));
        $sql   = 'SELECT rowid, fk_ticket FROM ' . $p . $this->table_element . ' WHERE entity IN (' . getEntity($this->element) . ')';
        $sql  .= ' AND status <> ' . self::STATUS_DELETED . ' AND (fk_soc IS NULL OR fk_soc = 0)';
        $sql  .= ' AND (rowid = ' . ((int) $this->id) . ($email !== '' ? " OR LOWER(email_from) = '" . $this->db->escape($email) . "'" : '') . ')';
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            return false;
        }
        $ids     = [];
        $tickets = [];
        while ($obj = $this->db->fetch_object($resql)) {
            $ids[] = (int) $obj->rowid;
            if ((int) $obj->fk_ticket > 0) {
                $tickets[] = (int) $obj->fk_ticket;
            }
        }
        if (empty($ids)) {
            return [];
        }

        $this->db->begin();
        $sql  = 'UPDATE ' . $p . $this->table_element . ' SET fk_soc = ' . $socId . ', fk_user_modif = ' . ((int) $user->id);
        $sql .= $contactId > 0 ? ', fk_socpeople = CASE WHEN fk_socpeople IS NULL OR fk_socpeople = 0 THEN ' . $contactId . ' ELSE fk_socpeople END' : '';
        $sql .= ' WHERE rowid IN (' . implode(',', $ids) . ')';
        $ok   = (bool) $this->db->query($sql);
        // A ticket already given a thirdparty by hand keeps it
        if ($ok && !empty($tickets) && isModEnabled('ticket')) {
            $ok = (bool) $this->db->query('UPDATE ' . $p . 'ticket SET fk_soc = ' . $socId . ' WHERE rowid IN (' . implode(',', $tickets) . ') AND (fk_soc IS NULL OR fk_soc = 0)');
        }
        if (!$ok) {
            $this->error = $this->db->lasterror();
            $this->db->rollback();
            return false;
        }
        $this->db->commit();

        if (in_array((int) $this->id, $ids, true)) {
            $this->fk_soc = $socId;
        }

        return $ids;
    }

    /**
     * State from the tick done, and who ticked it and when (kept while ticked, cleared when unticked). A request
     * subcontracted is done by its subcontractor: never by the one who ticks it; it becomes done by default when it is
     * subcontracted. Invoiced is left to the invoice
     *
     * @param  User        $user   User saving
     * @param  object|null $before Ticks saved in the database (null on creation)
     * @return void
     */
    protected function stampFlags(User $user, ?object $before): void
    {
        $this->done          = empty($this->done) ? 0 : 1;
        $this->subcontracted = empty($this->subcontracted) ? 0 : 1;
        $this->invoiced      = array_key_exists((int) $this->invoiced, self::INVOICE_LABELS) ? (int) $this->invoiced : self::INVOICE_NONE;
        $wasDone             = $before !== null && !empty($before->done);
        // Subcontracted now: done by default (nothing left to do here), unless its state is chosen with it, or it is
        // erroneous. Only then: set back to pending afterwards, it stays so
        $subcontractedNow = $this->subcontracted && ($before === null || empty($before->subcontracted));
        if ($subcontractedNow && !$this->stateChosen && !in_array((int) $this->status, self::STATES_ASIDE, true)) {
            $this->done = 1;
        }
        $this->stateChosen = false;
        // A date typed on the card, or given on creation (request typed by hand afterwards): the day the request was
        // really done (the DGD sent), kept. Ticked now without one: stamped now
        $savedDate = $before !== null && !empty($before->date_done) ? (int) $this->db->jdate($before->date_done) : 0;
        $dateGiven = !empty($this->date_done) && (int) $this->date_done !== $savedDate;
        if ($this->done && !$wasDone) {
            $this->date_done    = $dateGiven ? $this->date_done : dol_now();
            $this->fk_user_done = $user->id > 0 && !$this->subcontracted ? $user->id : null;
        } elseif ($this->done && empty($this->date_done)) {
            // Done still, its date emptied on the card: done now
            $this->date_done = dol_now();
        } elseif (!$this->done) {
            $this->date_done    = null;
            $this->fk_user_done = null;
        }
        // Subcontracted: done by the subcontractor, never by the one who ticked done before
        if ($this->subcontracted) {
            $this->fk_user_done = null;
        }
        // Not done: erroneous stays so, anything else is pending
        if ((int) $this->status !== self::STATUS_DELETED) {
            $this->status = $this->done ? self::STATUS_DONE : (in_array((int) $this->status, self::STATES_ASIDE, true) ? (int) $this->status : self::STATUS_PENDING);
        }
    }

    /**
     * The ticks done and invoiced are shown as ticks, saved at once (js/modules/tmd.js), on the card as in the list
     *
     * @param  array        $val       Array of properties for field to show
     * @param  string       $key       Key of attribute
     * @param  mixed        $value     Preselected value to show (for date type it must be in timestamp format, for amount or price it must be a php numeric value)
     * @param  string       $moreparam To add more parameters on html input tag
     * @param  string       $keysuffix Prefix string to add into name and id of field (can be used to avoid duplicate names)
     * @param  string       $keyprefix Suffix string to add into name and id of field (can be used to avoid duplicate names)
     * @param  mixed        $morecss   Value for css to define size. May also be a numeric.
     * @return string
     */
    public function showOutputField($val, $key, $value, $moreparam = '', $keysuffix = '', $keyprefix = '', $morecss = '')
    {
        global $user;

        if (in_array($key, ['done', 'subcontracted'], true) && $this->id > 0) {
            require_once __DIR__ . '/../lib/dolitmd.lib.php';
            return dolitmd_flag_html($this, $key, $user->hasRight('dolitmd', 'tmd', 'write'));
        }
        // Done by the subcontractor of a request subcontracted
        if ($key === 'fk_user_done' && $this->id > 0 && !empty($this->subcontracted)) {
            require_once __DIR__ . '/../lib/dolitmd.lib.php';
            return dolitmd_done_by_html($this, false);
        }
        // Invoicing: read on the invoice, never ticked, with the invoice
        if ($key === 'invoiced' && $this->id > 0) {
            require_once __DIR__ . '/../lib/dolitmd.lib.php';
            return dolitmd_invoice_state_html($this) . dolitmd_invoice_html($this);
        }
        // Deadline: late or near, as in the list
        if ($key === 'date_due' && $this->id > 0) {
            require_once __DIR__ . '/../lib/dolitmd.lib.php';
            return dolitmd_due_html($this);
        }
        // Unknown sender: its address and the button that creates its thirdparty, as in the list
        if ($key === 'fk_soc' && $this->id > 0 && empty($this->fk_soc) && !empty($this->email_from)) {
            require_once __DIR__ . '/../lib/dolitmd.lib.php';
            return dolitmd_sender_html($this, dolitmd_can_create_thirdparty($user));
        }

        return parent::showOutputField($val, $key, $value, $moreparam, $keysuffix, $keyprefix, $morecss);
    }

    /**
     * A TMD request stays editable whatever its state (the ticks may be changed back), deleted ones excepted
     *
     * @return bool
     */
    public function isModifiable(): bool
    {
        return (int) $this->status >= self::STATUS_PENDING;
    }

    /**
     * A TMD request is never locked
     *
     * @return bool
     */
    public function isLockable(): bool
    {
        return false;
    }

    /**
     * Return the label of a status
     *
     * @param  int    $status Id status
     * @param  int    $mode   0 = long label, 1 = short label, 2 = Picto + short label, 3 = Picto, 4 = Picto + long label, 5 = Short label + Picto, 6 = Long label + Picto
     * @return string         Label of status
     */
    public function LibStatut(int $status, int $mode = 0): string
    {
        global $langs;

        $labels = [
            self::STATUS_DELETED       => ['Deleted', 'status9'],
            // Amber to do, green done, brown erroneous (as a refused piece of Dolibarr): the colours of the cards above
            // the list
            self::STATUS_PENDING       => ['TmdStatusPending', 'status1'],
            self::STATUS_DONE          => ['TmdStatusDone', 'status4'],
            self::STATUS_ERRONEOUS     => ['TmdStatusErroneous', 'status8'],
        ];
        $info  = $labels[$status] ?? $labels[self::STATUS_PENDING];
        $label = $langs->transnoentitiesnoconv($info[0]);

        return dolGetStatus($label, $label, '', $info[1], $mode, '', !empty($info[2]) ? ['badgeParams' => ['css' => $info[2]]] : []);
    }

    /**
     * Count the requests per state, for the cards above the list
     *
     * @return array<int,int> State => number of requests
     */
    public function countByStatus(): array
    {
        $out = [self::STATUS_PENDING => 0, self::STATUS_DONE => 0, self::STATUS_ERRONEOUS => 0];
        $sql = 'SELECT status, COUNT(rowid) AS nb FROM ' . $this->db->prefix() . $this->table_element;
        $sql .= ' WHERE entity IN (' . getEntity($this->element) . ') AND status >= 0 GROUP BY status';
        $resql = $this->db->query($sql);
        while ($resql && ($obj = $this->db->fetch_object($resql))) {
            $out[(int) $obj->status] = (int) $obj->nb;
        }

        return $out;
    }

    /**
     * Count the requests subcontracted, to invoice, invoiced and paid, for the cards above the list. To invoice: done
     * (by us or by the subcontractor), its invoice not issued yet (none or draft). Invoiced: issued and not paid, or
     * legacy
     *
     * @return array{subcontracted:int,toInvoice:int,invoiced:int,paid:int}
     */
    public function countFollowUp(): array
    {
        $obj = $this->db->getRow('SELECT SUM(CASE WHEN subcontracted = 1 THEN 1 ELSE 0 END) AS subcontracted,'
            . ' SUM(CASE WHEN status = ' . self::STATUS_DONE . ' AND invoiced IN (' . self::INVOICE_NONE . ', ' . self::INVOICE_DRAFT . ') THEN 1 ELSE 0 END) AS to_invoice,'
            . ' SUM(CASE WHEN invoiced IN (' . self::INVOICE_ISSUED . ', ' . self::INVOICE_LEGACY . ') THEN 1 ELSE 0 END) AS invoiced,'
            . ' SUM(CASE WHEN invoiced = ' . self::INVOICE_PAID . ' THEN 1 ELSE 0 END) AS paid'
            . ' FROM ' . $this->db->prefix() . $this->table_element . ' WHERE entity IN (' . getEntity($this->element) . ') AND status >= 0');

        return [
            'subcontracted' => is_object($obj) ? (int) $obj->subcontracted : 0,
            'toInvoice'     => is_object($obj) ? (int) $obj->to_invoice : 0,
            'invoiced'      => is_object($obj) ? (int) $obj->invoiced : 0,
            'paid'          => is_object($obj) ? (int) $obj->paid : 0,
        ];
    }

    /**
     * SQL of the person of a request: who did it (« Done by »), else the user its ticket is assigned to. A request
     * subcontracted has none: the subcontractor did it (its « Done by » shows the subcontractor), never the one its
     * ticket is assigned to
     *
     * @param  string $alias Alias of the table of the requests
     * @return string
     */
    public function personSqlExpression(string $alias = 't'): string
    {
        return 'CASE WHEN ' . $alias . '.subcontracted = 1 THEN NULL'
            . ' ELSE COALESCE(NULLIF(' . $alias . '.fk_user_done, 0), (SELECT tk.fk_user_assign FROM ' . $this->db->prefix() . 'ticket AS tk WHERE tk.rowid = ' . $alias . '.fk_ticket)) END';
    }

    /**
     * Condition on the person of the requests (personSqlExpression()), empty for everyone
     *
     * @param  int    $userId Id of the user, 0 for everyone
     * @param  string $alias  Alias of the table of the requests
     * @return string         SQL starting with AND, or empty
     */
    public function personSql(int $userId, string $alias = 't'): string
    {
        return $userId > 0 ? ' AND ' . $this->personSqlExpression($alias) . ' = ' . $userId : '';
    }

    /**
     * Users who are the person of at least one request (personSqlExpression()), for the menus « Person » of the list
     * and of the statistics
     *
     * @return array<int,User> Id => user, by full name
     */
    public function persons(): array
    {
        global $langs;

        require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';

        $rows    = $this->db->getRows('SELECT DISTINCT ' . $this->personSqlExpression() . ' AS person FROM ' . $this->db->prefix() . $this->table_element . ' AS t'
            . ' WHERE t.entity IN (' . getEntity($this->element) . ') AND t.status >= 0 LIMIT 500');
        $persons = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $userId = (int) $row->person;
            $person = new User($this->db);
            if ($userId > 0 && $person->fetch($userId) > 0) {
                $persons[$userId] = $person;
            }
        }
        uasort($persons, static fn (User $a, User $b): int => strnatcasecmp($a->getFullName($langs), $b->getFullName($langs)));

        return $persons;
    }

    /**
     * Counters above the list and the amounts excluding tax of its invoicing, over the requests of the filters of its
     * context (dolitmd_list_context(): period of reception, person, category). A request on an invoice weighs its share
     * of it (total excluding tax by its number of requests); a request done on no invoice yet, the price of the service
     * of the setup for its thirdparty; a request subcontracted, the cost of its subcontracting (none typed: nothing)
     *
     * @param  array{start:int|null,end:int|null,person:int,category:string|null} $context Filters of the context
     * @return array{counts:array<string,int>,amounts:array<string,float>}
     */
    public function bannerFigures(array $context): array
    {
        $prefix = $this->db->prefix();
        $where  = ' WHERE t.entity IN (' . getEntity($this->element) . ') AND t.status >= 0' . $this->personSql((int) ($context['person'] ?? 0));
        if (!empty($context['start'])) {
            $where .= " AND t.date_mail >= '" . $this->db->idate($context['start']) . "'";
        }
        if (!empty($context['end'])) {
            $where .= " AND t.date_mail <= '" . $this->db->idate($context['end']) . "'";
        }
        if (!empty($context['category'])) {
            $where .= " AND t.category = '" . $this->db->escape($context['category']) . "'";
        }

        $share = 'CASE WHEN f.rowid IS NULL OR n.nb IS NULL THEN 0 ELSE f.total_ht / n.nb END';
        $late  = 't.status NOT IN (' . implode(',', self::STATES_ASIDE) . ') AND t.done = 0 AND t.subcontracted = 0 AND t.date_due IS NOT NULL'
            . " AND t.date_due < '" . $this->db->idate(dol_get_first_hour(dol_now())) . "'";
        $toInvoice = 't.status = ' . self::STATUS_DONE . ' AND t.invoiced IN (' . self::INVOICE_NONE . ', ' . self::INVOICE_DRAFT . ')';
        $invoiced  = 't.invoiced IN (' . self::INVOICE_ISSUED . ', ' . self::INVOICE_LEGACY . ')';
        $obj = $this->db->getRow('SELECT COUNT(t.rowid) AS nb_all,'
            . ' SUM(CASE WHEN ' . $late . ' THEN 1 ELSE 0 END) AS nb_late,'
            . ' SUM(CASE WHEN t.status = ' . self::STATUS_PENDING . ' THEN 1 ELSE 0 END) AS nb_pending,'
            . ' SUM(CASE WHEN t.status = ' . self::STATUS_DONE . ' THEN 1 ELSE 0 END) AS nb_done,'
            . ' SUM(CASE WHEN t.status = ' . self::STATUS_ERRONEOUS . ' THEN 1 ELSE 0 END) AS nb_erroneous,'
            . ' SUM(CASE WHEN t.subcontracted = 1 THEN 1 ELSE 0 END) AS nb_subcontracted,'
            . ' SUM(CASE WHEN t.subcontracted = 1 THEN COALESCE(t.subcontractor_cost, 0) ELSE 0 END) AS amount_subcontracted,'
            . ' SUM(CASE WHEN ' . $toInvoice . ' THEN 1 ELSE 0 END) AS nb_to_invoice,'
            // A request on no invoice weighs the price of the service (uninvoicedAmount()), even when its invoice was
            // abandoned: only a draft weighs its share
            . ' SUM(CASE WHEN ' . $toInvoice . ' AND t.invoiced = ' . self::INVOICE_DRAFT . ' THEN ' . $share . ' ELSE 0 END) AS amount_to_invoice,'
            . ' SUM(CASE WHEN t.invoiced = ' . self::INVOICE_DRAFT . ' THEN 1 ELSE 0 END) AS nb_draft,'
            . ' SUM(CASE WHEN t.invoiced = ' . self::INVOICE_DRAFT . ' THEN ' . $share . ' ELSE 0 END) AS amount_draft,'
            . ' SUM(CASE WHEN ' . $invoiced . ' THEN 1 ELSE 0 END) AS nb_invoiced,'
            . ' SUM(CASE WHEN ' . $invoiced . ' THEN ' . $share . ' ELSE 0 END) AS amount_invoiced,'
            . ' SUM(CASE WHEN t.invoiced = ' . self::INVOICE_PAID . ' THEN 1 ELSE 0 END) AS nb_paid,'
            . ' SUM(CASE WHEN t.invoiced = ' . self::INVOICE_PAID . ' THEN ' . $share . ' ELSE 0 END) AS amount_paid'
            . ' FROM ' . $prefix . $this->table_element . ' AS t'
            . ' LEFT JOIN ' . $prefix . 'facture AS f ON f.rowid = t.fk_facture'
            // Requests of each invoice, whatever their state: the invoice is shared among all of them
            . ' LEFT JOIN (SELECT fk_facture, COUNT(rowid) AS nb FROM ' . $prefix . $this->table_element . ' WHERE fk_facture > 0 GROUP BY fk_facture) AS n ON n.fk_facture = t.fk_facture'
            . $where);

        $counts  = [];
        $amounts = [];
        foreach (['all', 'late', 'pending', 'done', 'erroneous', 'subcontracted', 'to_invoice', 'draft', 'invoiced', 'paid'] as $key) {
            $counts[lcfirst(str_replace('_', '', ucwords($key, '_')))] = is_object($obj) ? (int) $obj->{'nb_' . $key} : 0;
        }
        foreach (['subcontracted', 'to_invoice', 'draft', 'invoiced', 'paid'] as $key) {
            $amounts[lcfirst(str_replace('_', '', ucwords($key, '_')))] = is_object($obj) ? (float) $obj->{'amount_' . $key} : 0.0;
        }
        $amounts['toInvoice'] += $this->uninvoicedAmount($where);

        return ['counts' => $counts, 'amounts' => $amounts];
    }

    /**
     * Amount excluding tax the requests done on no invoice yet would be invoiced: the price of the service of the setup
     * for the thirdparty of each, as « Create the invoices » takes it (its base price without thirdparty)
     *
     * @param  string $where Conditions on the requests (alias t), starting with WHERE
     * @return float
     */
    protected function uninvoicedAmount(string $where): float
    {
        if (getDolGlobalInt('DOLITMD_INVOICE_PRODUCT') <= 0) {
            return 0.0;
        }
        $rows = $this->db->getRows('SELECT t.fk_soc, COUNT(t.rowid) AS nb FROM ' . $this->db->prefix() . $this->table_element . ' AS t' . $where
            . ' AND t.status = ' . self::STATUS_DONE . ' AND t.invoiced = ' . self::INVOICE_NONE . ' GROUP BY t.fk_soc LIMIT 1000');
        $amount = 0.0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $amount += $this->servicePrice((int) $row->fk_soc) * (int) $row->nb;
        }

        return $amount;
    }

    /**
     * Price excluding tax of the service of the setup for a thirdparty, as « Create the invoices » takes it (its base
     * price without thirdparty), read once per thirdparty
     *
     * @param  int   $socId Id of the thirdparty, 0 for none
     * @return float        0 without service in the setup
     */
    public function servicePrice(int $socId): float
    {
        global $mysoc;

        static $products = [];
        static $prices   = [];

        $productId = getDolGlobalInt('DOLITMD_INVOICE_PRODUCT');
        if ($productId <= 0) {
            return 0.0;
        }
        if (isset($prices[$productId][$socId])) {
            return $prices[$productId][$socId];
        }
        if (!array_key_exists($productId, $products)) {
            require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
            $product              = new Product($this->db);
            $products[$productId] = $product->fetch($productId) > 0 ? $product : null;
        }
        $product = $products[$productId];
        if ($product === null) {
            return 0.0;
        }

        $price = (float) $product->price;
        if ($socId > 0) {
            require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
            $thirdparty = new Societe($this->db);
            if ($thirdparty->fetch($socId) > 0) {
                $price = (float) ($product->getSellPrice($mysoc, $thirdparty)['pu_ht'] ?? $price);
            }
        }

        return $prices[$productId][$socId] = $price;
    }

    /**
     * Request already made for a mail
     *
     * @param  string $messageId Message-ID of the mail
     * @return int               Id of the request, 0 when none
     */
    public function fetchIdByMessageId(string $messageId): int
    {
        if ($messageId === '') {
            return 0;
        }
        $obj = $this->db->getRow('SELECT rowid FROM ' . $this->db->prefix() . $this->table_element . " WHERE message_id = '" . $this->db->escape($messageId) . "' AND entity IN (" . getEntity($this->element) . ')');

        return is_object($obj) ? (int) $obj->rowid : 0;
    }

    /**
     * Return description of the request for the event of the agenda
     *
     * @return string
     */
    public function getTriggerDescription(): string
    {
        global $langs;

        $ret = parent::getTriggerDescription();
        $ret .= (dol_strlen((string) $this->email_from) > 0 ? $langs->transnoentities('TmdEmailFrom') . ' : ' . $this->email_from . '<br>' : '');
        $ret .= (dol_strlen((string) $this->software_ref) > 0 ? $langs->transnoentities('TmdSoftwareRef') . ' : ' . $this->software_ref . '<br>' : '');

        return $ret;
    }
}
