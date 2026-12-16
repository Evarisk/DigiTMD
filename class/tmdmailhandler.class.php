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
 * \file    class/tmdmailhandler.class.php
 * \ingroup dolitmd
 * \brief   A mail received on the TMD mailbox (module Inbox) becomes a ticket and a TMD request
 */

// Load Dolibarr libraries
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/contact/class/contact.class.php';
require_once DOL_DOCUMENT_ROOT . '/ticket/class/ticket.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';

// Load DoliTMD libraries
require_once __DIR__ . '/tmd.class.php';
require_once __DIR__ . '/../lib/dolitmd.lib.php';

/**
 * Class TmdMailHandler
 *
 * Two ways in, the same work: the trigger INBOX_MAIL_RECEIVED of Inbox (at once) and the scheduled job cronCatchUp()
 * (every 5 minutes, for an Inbox without this trigger or a mail missed). One request per mail: the Message-ID is
 * unique among the requests.
 */
class TmdMailHandler
{
    /**
     * People of one mail made contacts of its ticket at most: a mail sent to a whole list never fills the contacts
     */
    public const MAX_COPIED_CONTACTS = 20;

    /**
     * @var DoliDB Database handler
     */
    public $db;

    /**
     * @var string Error
     */
    public $error = '';

    /**
     * @var string[] Errors
     */
    public $errors = [];

    /**
     * @var string Output of the scheduled job
     */
    public $output = '';

    /**
     * @var int[] Other mailboxes of Inbox whose addresses are never people in copy: the mailbox of a mail linked by hand
     */
    protected $otherMailboxIds = [];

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
     * Mailbox chosen in the setup of the module, when it is still a mailbox of Inbox
     *
     * @return object|null Row of llx_inbox_account (rowid, email, status)
     */
    public static function configuredMailbox(DoliDB $db): ?object
    {
        global $conf;

        $mailboxId = getDolGlobalInt('DOLITMD_INBOX_ACCOUNT');
        if ($mailboxId <= 0 || !isModEnabled('inbox')) {
            return null;
        }
        $row = $db->getRow('SELECT rowid, email, status FROM ' . $db->prefix() . 'inbox_account WHERE rowid = ' . $mailboxId . ' AND entity = ' . ((int) $conf->entity));

        return is_object($row) ? $row : null;
    }

    /**
     * People the tickets are assigned to (setup, comma separated), in their order, active internal users only
     *
     * @param  DoliDB $db Database handler
     * @return int[]      Ids of the users, the first one first
     */
    public static function assignUserIds(DoliDB $db): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', explode(',', getDolGlobalString('DOLITMD_TICKET_USER')))) as $userId) {
            if ($userId <= 0) {
                continue;
            }
            $assignUser = new User($db);
            if ($assignUser->fetch($userId) > 0 && !empty($assignUser->statut) && empty($assignUser->socid)) {
                $out[] = $userId;
            }
        }

        return $out;
    }

    /**
     * Mails of a mailbox received: a ticket and a request for each one (trigger INBOX_MAIL_RECEIVED)
     *
     * @param  object $mailbox Mailbox (InboxAccount or its row: id or rowid, email)
     * @param  int[]  $mailIds Rows of llx_inbox_mail
     * @param  User   $user    User running the synchronisation
     * @return int             Requests created
     */
    public function handleReceived(object $mailbox, array $mailIds, User $user): int
    {
        $created = 0;
        foreach ($mailIds as $mailId) {
            // A mail that fails never stops the others nor the synchronisation of Inbox
            try {
                if ($this->handleMail($mailbox, (int) $mailId, $user) > 0) {
                    $created++;
                }
            } catch (Throwable $e) {
                $this->errors[] = $e->getMessage();
                dol_syslog(__METHOD__ . ' mail ' . ((int) $mailId) . ' : ' . $e->getMessage(), LOG_ERR);
            }
        }

        return $created;
    }

    /**
     * One mail received: its ticket (assigned, linked to the thirdparty and the contact of the sender, the mail and its
     * attachments with it) and its TMD request
     *
     * @param  object $mailbox Mailbox (InboxAccount or its row: id or rowid, email)
     * @param  int    $mailId  Row of llx_inbox_mail
     * @param  User   $user    User running the synchronisation
     * @return int             Id of the request, 0 when nothing to do, < 0 on error
     */
    public function handleMail(object $mailbox, int $mailId, User $user): int
    {
        global $langs;

        $langs->load('dolitmd@dolitmd');
        $p         = $this->db->prefix();
        $mailboxId = (int) ($mailbox->id ?? $mailbox->rowid ?? 0);
        $row       = $this->db->getRow('SELECT rowid, fk_account, message_id, in_reply_to, refs, date_mail, date_received, from_email, from_name, to_text, cc_text, subject, snippet, requester_email FROM ' . $p . 'inbox_mail WHERE rowid = ' . $mailId . ' AND fk_account = ' . $mailboxId);
        if (!is_object($row)) {
            return 0;
        }

        $messageId = (string) $row->message_id;
        $tmd       = new Tmd($this->db);
        if ($tmd->fetchIdByMessageId($messageId) > 0 || $this->replyKnown($messageId)) {
            return 0;
        }

        // Never a request: a mail of the mailbox itself, a report of a mail server
        $fromEmail = strtolower(trim((string) $row->from_email));
        if ($fromEmail === strtolower(trim((string) ($mailbox->email ?? ''))) || preg_match('/^(mailer-daemon|postmaster)@/i', $fromEmail)) {
            return 0;
        }

        $author = $this->author($user);
        if ($author === null) {
            $this->error = 'NoAuthor';
            dol_syslog(__METHOD__ . ' no user to create the ticket of mail ' . $mailId, LOG_ERR);
            return -1;
        }

        // The requester of a site (data source of Inbox) is the real sender
        $sender               = strtolower(trim((string) ($row->requester_email ?: $row->from_email)));
        $message              = $this->readMessage((string) ($mailbox->email ?? ''), $messageId, $author);
        $dateMail             = $row->date_received ? $this->db->jdate($row->date_received) : ($row->date_mail ? $this->db->jdate($row->date_mail) : dol_now());

        // An answer about a request: a message of its ticket, never a new request. A mail of the thread of a request
        // whose subject is about something else is a new request: a customer writes it by answering an old request in
        // Outlook and changing the subject
        $parentId = $this->findParentRequest($row);
        // An answer of a thread the mailbox only gets in copy (a consultant answering the customer): never a request,
        // kept in the ticket of the thread whatever its subject
        if ($parentId <= 0 && $this->isCopiedAnswer($row, $mailbox)) {
            $parentId = $this->findParentRequest($row, false);
            if ($parentId <= 0) {
                $this->leaveOut($row, $sender, $dateMail);
                return 0;
            }
        }
        if ($parentId > 0) {
            $this->appendReply($parentId, $row, $message, $sender, $dateMail, $author, $mailbox);
            return 0;
        }

        $subject = trim((string) $row->subject) !== '' ? trim((string) $row->subject) : $langs->transnoentities('TmdMailNoSubject');
        $tmd     = $this->createRequest($row, $message, $subject, $sender, $dateMail, $author, $mailbox);

        return $tmd !== null ? (int) $tmd->id : -1;
    }

    /**
     * Ticket and request of a mail: the ticket (assigned, linked to the thirdparty and the contact of the sender, the
     * text and the attachments of the mail) then the request. A mail received, or a message of a thread taken out as a
     * request of its own (TmdMerger::split(): no mail parsed, its text in the snippet of the row, no acknowledgement)
     *
     * @param  object            $row      Row of llx_inbox_mail (message_id, subject, snippet, to_text, cc_text...)
     * @param  InboxMessage|null $message  Mail parsed, null: the text is the snippet of the row
     * @param  string            $subject  Subject of the request
     * @param  string            $sender   Address of the sender
     * @param  int               $dateMail Date of the mail
     * @param  User              $author   User creating
     * @param  object|null       $mailbox  Mailbox (InboxAccount or its row): the people of the mail made contacts of the ticket
     * @param  bool              $ack      Send the acknowledgement of the setup
     * @param  array             $fields   Known already (public form, TmdPublicRequest): category, doc_ref, order_ref, destination
     * @return Tmd|null                    Request created, null on error
     */
    public function createRequest(object $row, $message, string $subject, string $sender, int $dateMail, User $author, ?object $mailbox, bool $ack = true, array $fields = []): ?Tmd
    {
        global $conf;

        $messageId           = trim((string) ($row->message_id ?? ''));
        [$socId, $contactId] = $this->findSender($sender);
        // Address unknown: the thirdparty of its previous requests, else the only one of its company domain
        if ($socId <= 0) {
            $socId = $this->guessThirdparty($sender);
        }

        // ADR, IATA or IMDG: named by the subject, else by the text of the mail. By air or by sea, the request is
        // subcontracted (Tmd::create()): no mail to the customer, the subcontractor answers him. Chosen on the public
        // form: taken as it is
        $category = Tmd::normalizeCategory($fields['category'] ?? null) ?? Tmd::categoryFromMail($subject, $this->bodyText($message, (string) $row->snippet));
        $notify   = !Tmd::isSubcontractedCategory($category);

        $this->db->begin();

        $ticket = $this->createTicket($row, $message, $subject, $sender, $socId, $contactId, $dateMail, $author, $notify);
        if ($ticket === null) {
            $this->db->rollback();
            return null;
        }

        $tmd               = new Tmd($this->db);
        $tmd->label        = dol_trunc($subject, 255, 'right', 'UTF-8', 1);
        $tmd->category     = $category;
        $tmd->fk_soc       = $socId > 0 ? $socId : null;
        $tmd->fk_socpeople = $contactId > 0 ? $contactId : null;
        $tmd->fk_ticket    = $ticket->id;
        $tmd->email_from   = $sender;
        $tmd->message_id   = $messageId !== '' ? $messageId : null;
        $tmd->date_mail    = $dateMail;
        $tmd->entity       = $conf->entity;
        foreach (['doc_ref' => 32, 'order_ref' => 64, 'destination' => 128] as $field => $length) {
            if (trim((string) ($fields[$field] ?? '')) !== '') {
                $tmd->$field = dol_trunc(trim((string) $fields[$field]), $length, 'right', 'UTF-8', 1);
            }
        }
        if ($tmd->create($author) <= 0) {
            $this->error  = $tmd->error;
            $this->errors = array_merge($this->errors, $tmd->errors);
            dol_syslog(__METHOD__ . ' request of mail ' . ((int) ($row->rowid ?? 0)) . ' not created: ' . $tmd->error . ' ' . implode(', ', $tmd->errors), LOG_ERR);
            $this->db->rollback();
            return null;
        }

        $this->db->commit();

        // Read again: right after its creation, its reference in memory is still the provisional one
        $tmd->fetch($tmd->id);

        // Out of the transaction: a failure here keeps the ticket and the request
        $this->saveAttachments($ticket, $message);
        if ((int) ($row->rowid ?? 0) > 0) {
            $this->linkMail($row, $ticket);
            if ($mailbox !== null) {
                $this->addCopiedContacts($ticket, $row, $message, $mailbox, $author);
            }
        }
        if ($ack && empty($tmd->subcontracted)) {
            require_once __DIR__ . '/tmdmailer.class.php';
            (new TmdMailer($this->db))->sendAck($tmd, $author);
        }

        return $tmd;
    }

    /**
     * Mail already added as an answer to a request
     *
     * @param  string $messageId Message-ID
     * @return bool
     */
    protected function replyKnown(string $messageId): bool
    {
        if ($messageId === '') {
            return false;
        }

        return is_object($this->db->getRow('SELECT rowid FROM ' . $this->db->prefix() . "dolitmd_tmd_reply WHERE message_id = '" . $this->db->escape($messageId) . "' AND entity IN (" . getEntity('tmd') . ')'));
    }

    /**
     * An answer (In-Reply-To, or a subject in « RE: ») where the TMD mailbox is not among the recipients, in copy only:
     * someone answering another person of a thread the mailbox never had as a request. A new mail with the mailbox in
     * copy, or a forward (« TR: »), stays a request
     *
     * @param  object $row     Row of llx_inbox_mail
     * @param  object $mailbox Mailbox (InboxAccount or its row)
     * @return bool
     */
    protected function isCopiedAnswer(object $row, object $mailbox): bool
    {
        if (trim((string) $row->in_reply_to) === '' && !preg_match('/^\s*(re|aw|sv|antw)\s*:/i', (string) $row->subject)) {
            return false;
        }
        $to = strtolower((string) $row->to_text);
        foreach ($this->ownAddresses($mailbox) as $address) {
            if (strpos($to, $address) !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * A mail read and left out: kept in the answers with no request (fk_tmd 0), so that the scheduled job never takes it
     * again (it would fill its 50 mails a run with the same ones)
     *
     * @param  object $row      Row of llx_inbox_mail
     * @param  string $sender   Address of the sender
     * @param  int    $dateMail Date of the mail
     * @return void
     */
    protected function leaveOut(object $row, string $sender, int $dateMail): void
    {
        global $conf;

        if (trim((string) $row->message_id) === '') {
            return;
        }
        $sql  = 'INSERT INTO ' . $this->db->prefix() . 'dolitmd_tmd_reply (entity, fk_tmd, message_id, email_from, date_mail, date_creation) VALUES (' . ((int) $conf->entity) . ', 0, ';
        $sql .= "'" . $this->db->escape((string) $row->message_id) . "', '" . $this->db->escape($sender) . "', '" . $this->db->idate($dateMail) . "', '" . $this->db->idate(dol_now()) . "')";
        $this->db->query($sql);
        dol_syslog(__METHOD__ . ' mail ' . $row->rowid . ' from ' . $sender . ' left out: an answer with the TMD mailbox in copy only', LOG_INFO);
    }

    /**
     * Request an answer is about: the Message-ID of a request, or of a mail added to it (an answer, the first mail of a
     * request merged into it), in its references when its subject is about this request (isAboutRequest()), the track
     * id of Dolibarr of a ticket of a request (a mail written from the ticket), else the reference of a ticket or of a
     * request in its subject. A request merged into another one gives that one
     *
     * @param  object $row          Row of llx_inbox_mail (message_id, in_reply_to, refs, subject)
     * @param  bool   $checkSubject False: the newest request of the thread, whatever the subject of the mail
     * @return int                  Id of the request, 0 when the mail is a new request
     */
    public function findParentRequest(object $row, bool $checkSubject = true): int
    {
        $p      = $this->db->prefix();
        $entity = getEntity('tmd');

        $ids = [];
        foreach ([(string) $row->in_reply_to, (string) $row->refs] as $value) {
            if (preg_match_all('/<([^<>\s]+)>/', $value, $matches)) {
                $ids = array_merge($ids, $matches[1]);
            } elseif (strpos($value, '@') !== false) {
                $ids = array_merge($ids, preg_split('/\s+/', trim($value)));
            }
        }
        $ids = array_values(array_diff(array_unique(array_filter(array_map('trim', $ids))), [(string) $row->message_id]));

        if ($ids) {
            $in  = implode(',', array_map(function ($id) {
                return "'" . $this->db->escape($id) . "'";
            }, array_slice($ids, 0, 50)));
            // Every request of the thread, the newest first: the mail goes to the one its subject is about. A request
            // of the thread by its first mail, or by a mail added to it (an answer, the first mail of a request merged
            // into it: TmdMerger), with the subject of that mail too (reply_subject)
            $select  = 'SELECT t.rowid, t.ref, t.label, k.ref AS ticket_ref, k.track_id,';
            $select .= ' (SELECT m.subject FROM ' . $p . 'inbox_mail AS m WHERE m.message_id = t.message_id ORDER BY m.rowid LIMIT 1) AS first_subject';
            $sql     = $select . ', NULL AS reply_subject FROM ' . $p . 'dolitmd_tmd AS t LEFT JOIN ' . $p . 'ticket AS k ON k.rowid = t.fk_ticket';
            $sql    .= ' WHERE t.entity IN (' . $entity . ') AND t.status >= 0 AND t.message_id IN (' . $in . ')';
            $sql    .= ' UNION ' . $select . ', COALESCE((SELECT m.subject FROM ' . $p . 'inbox_mail AS m WHERE m.message_id = r.message_id ORDER BY m.rowid LIMIT 1), o.label) AS reply_subject';
            $sql    .= ' FROM ' . $p . 'dolitmd_tmd_reply AS r INNER JOIN ' . $p . 'dolitmd_tmd AS t ON t.rowid = r.fk_tmd LEFT JOIN ' . $p . 'ticket AS k ON k.rowid = t.fk_ticket';
            $sql    .= ' LEFT JOIN ' . $p . 'dolitmd_tmd AS o ON o.message_id = r.message_id AND o.entity = r.entity AND o.status = ' . Tmd::STATUS_DELETED;
            $sql    .= ' WHERE r.entity IN (' . $entity . ') AND r.fk_tmd > 0 AND t.status >= 0 AND r.message_id IN (' . $in . ')';
            $rows    = $this->db->getRows('SELECT * FROM (' . $sql . ') AS thread ORDER BY rowid DESC LIMIT 50');
            foreach (is_array($rows) ? $rows : [] as $obj) {
                if (!$checkSubject || self::isAboutRequest((string) $row->subject, $obj)) {
                    return (int) $obj->rowid;
                }
            }
            foreach ($ids as $id) {
                if (preg_match('/-tic(\d+)@/', $id, $match)) {
                    $found = $this->liveRequest('fk_ticket = ' . ((int) $match[1]));
                    if ($found > 0) {
                        return $found;
                    }
                }
            }
        }

        $subject = (string) $row->subject;
        if (preg_match('/\b(TMD\d{4}-\d{4,})\b/', $subject, $match)) {
            $found = $this->liveRequest("ref = '" . $this->db->escape($match[1]) . "'");
            if ($found > 0) {
                return $found;
            }
        }
        if (preg_match_all('/\[([A-Za-z0-9_\-\/]{3,30})\]/', $subject, $matches)) {
            $in    = implode(',', array_map(function ($ref) {
                return "'" . $this->db->escape($ref) . "'";
            }, array_slice(array_unique($matches[1]), 0, 10)));
            $found = $this->liveRequest('fk_ticket IN (SELECT k.rowid FROM ' . $p . 'ticket AS k WHERE k.ref IN (' . $in . '))');
            if ($found > 0) {
                return $found;
            }
        }

        return 0;
    }

    /**
     * Request found by a condition (its ticket, its reference), the newest first: a request merged into another one
     * (deleted by the merge) gives the request it was merged into (TmdMerger::mergedInto())
     *
     * @param  string $where Condition on llx_dolitmd_tmd, escaped
     * @return int           Id of the request, 0 when none
     */
    protected function liveRequest(string $where): int
    {
        require_once __DIR__ . '/tmdmerger.class.php';

        $rows = $this->db->getRows('SELECT rowid, status FROM ' . $this->db->prefix() . 'dolitmd_tmd WHERE entity IN (' . getEntity('tmd') . ') AND ' . $where . ' ORDER BY rowid DESC LIMIT 10');
        foreach (is_array($rows) ? $rows : [] as $obj) {
            if ((int) $obj->status >= 0) {
                return (int) $obj->rowid;
            }
        }
        foreach (is_array($rows) ? $rows : [] as $obj) {
            $tmd = new Tmd($this->db);
            if ($tmd->fetch((int) $obj->rowid) > 0 && ($target = TmdMerger::mergedInto($tmd)) > 0) {
                return $target;
            }
        }

        return 0;
    }

    /**
     * A subject about a request: the reference of the request, of its ticket or the track id of its ticket, else its
     * subject (label of the request or subject of its first mail) with words added around it (« RE: », « RELANCE »,
     * « ANNULE ET REMPLACE PAR: ») but no other number: « DEMANDE DGD X1234567 PANAMA » is not about
     * « DEMANDE DGD X7654321 COLOMBIE », nor about « DGD »
     *
     * @param  string $subject Subject of the mail
     * @param  object $request Request: ref, label, ticket_ref, track_id, first_subject
     * @return bool
     */
    public static function isAboutRequest(string $subject, object $request): bool
    {
        $text = self::subjectKey($subject);
        if ($text === '') {
            return true;
        }
        foreach ([$request->ref ?? '', $request->ticket_ref ?? '', $request->track_id ?? ''] as $ref) {
            $ref = trim((string) $ref);
            if ($ref !== '' && stripos($subject, $ref) !== false) {
                return true;
            }
        }
        $numbers = self::subjectNumbers($text);
        foreach ([$request->label ?? '', $request->first_subject ?? '', $request->reply_subject ?? ''] as $known) {
            $key = self::subjectKey((string) $known);
            if ($key !== '' && strpos(' ' . $text . ' ', ' ' . $key . ' ') !== false && !array_diff($numbers, self::subjectNumbers($key))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Subject to compare: lower case without accents, without « RE: », « TR: » and the like, tags in brackets
     * ([TS2611-0001], [EXT]) nor punctuation
     *
     * @param  string $subject Subject of a mail
     * @return string          Words separated by a space
     */
    public static function subjectKey(string $subject): string
    {
        $text = dol_string_unaccent(mb_strtolower(trim($subject), 'UTF-8'));
        $text = (string) preg_replace('/\[[^\]]*\]/', ' ', $text);
        do {
            $before = $text;
            $text   = (string) preg_replace('/^\s*(re|ref|tr|fw|fwd|aw|wg|sv|vs|antw|rif)\s*:\s*/', '', $text);
        } while ($text !== $before);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }

    /**
     * Numbers of a subject (nomeref IDs, orders): its words with a digit, 4 characters or more
     *
     * @param  string $key Subject to compare (subjectKey())
     * @return string[]
     */
    protected static function subjectNumbers(string $key): array
    {
        return array_values(array_filter(explode(' ', $key), static function ($word) {
            return strlen($word) >= 4 && preg_match('/\d/', $word);
        }));
    }

    /**
     * An answer added to the ticket of its request: message of the ticket, attachments, mail linked in Inbox, and the
     * request counts it
     *
     * @param  int               $parentId Request
     * @param  object            $row      Row of llx_inbox_mail
     * @param  InboxMessage|null $message  Mail parsed
     * @param  string            $sender   Address of the sender
     * @param  int               $dateMail Date of the mail
     * @param  User              $author   User
     * @param  object            $mailbox  Mailbox (InboxAccount or its row: id or rowid, email)
     * @param  string            $title    Title of the message, empty: « Answer from <sender> »
     * @return bool
     */
    protected function appendReply(int $parentId, object $row, $message, string $sender, int $dateMail, User $author, object $mailbox, string $title = ''): bool
    {
        global $langs;

        global $conf;

        $parent = new Tmd($this->db);
        if ($parent->fetch($parentId) <= 0) {
            return false;
        }

        // Once per mail: the unique key refuses a second row (synchronisation and scheduled job at the same time)
        $p   = $this->db->prefix();
        $sql = 'INSERT INTO ' . $p . 'dolitmd_tmd_reply (entity, fk_tmd, message_id, email_from, date_mail, date_creation) VALUES (' . ((int) $conf->entity) . ', ' . ((int) $parent->id) . ', ';
        $sql .= "'" . $this->db->escape((string) $row->message_id) . "', '" . $this->db->escape($sender) . "', '" . $this->db->idate($dateMail) . "', '" . $this->db->idate(dol_now()) . "')";
        if (empty($row->message_id) || !$this->db->query($sql)) {
            return false;
        }
        // The last answer stays the newest one: a mail linked by hand from Inbox may be older
        $date = "'" . $this->db->idate($dateMail) . "'";
        $this->db->query('UPDATE ' . $p . 'dolitmd_tmd SET nb_replies = nb_replies + 1, date_last_reply = CASE WHEN date_last_reply IS NULL OR date_last_reply < ' . $date . ' THEN ' . $date . ' ELSE date_last_reply END WHERE rowid = ' . ((int) $parent->id));

        $ticket = new Ticket($this->db);
        if (empty($parent->fk_ticket) || $ticket->fetch((int) $parent->fk_ticket) <= 0) {
            return true;
        }
        $ticket->message = $this->bodyText($message, (string) $row->snippet);
        $ticket->private = 0;
        $eventId         = $ticket->createTicketMessage($author, 0, [], [], [], false, 0, $title !== '' ? $title : $langs->transnoentities('TmdReplyFrom', $sender));
        if ($eventId < 0) {
            dol_syslog(__METHOD__ . ' answer not added to ticket ' . $ticket->id . ': ' . $ticket->error, LOG_WARNING);
        } elseif ($eventId > 0) {
            // The message knows its mail: taken out of the thread as a request of its own, it keeps its subject and its
            // thread (TmdMerger::split()). At the date of its mail: the thread of the card is in the order of the mails
            $this->db->query('UPDATE ' . $p . "actioncomm SET email_msgid = '" . $this->db->escape(dol_trunc((string) $row->message_id, 255, 'right', 'UTF-8', 1)) . "'"
                . ", email_from = '" . $this->db->escape(dol_trunc($sender, 255, 'right', 'UTF-8', 1)) . "', email_subject = '" . $this->db->escape(dol_trunc((string) $row->subject, 255, 'right', 'UTF-8', 1)) . "'"
                . ', datep = ' . $date . ', datep2 = ' . $date
                . ' WHERE id = ' . ((int) $eventId));
        }
        $this->saveAttachments($ticket, $message, max(0, (int) $eventId));
        $this->linkMail($row, $ticket);
        $this->addCopiedContacts($ticket, $row, $message, $mailbox, $author, $sender);

        return true;
    }

    /**
     * People of a mail (its recipients and copies, and the sender of an answer) made external contacts of the ticket:
     * a message written from the ticket goes to all of them at once, as an answer to all. A known contact is used as
     * it is, else one is created. Never the TMD mailbox, the address the tickets write from, the sender of the request
     * (already the origin of the ticket) nor a robot
     *
     * @param  Ticket            $ticket  Ticket of the request
     * @param  object            $row     Row of llx_inbox_mail (from_name, to_text, cc_text)
     * @param  InboxMessage|null $message Mail parsed
     * @param  object            $mailbox Mailbox (InboxAccount or its row: id or rowid, email)
     * @param  User              $author  User
     * @param  string            $sender  Sender of an answer, empty for the mail of the request
     * @return int                        Contacts added to the ticket
     */
    protected function addCopiedContacts(Ticket $ticket, object $row, $message, object $mailbox, User $author, string $sender = ''): int
    {
        $known = [];
        foreach ((array) $ticket->liste_contact(-1, 'external') as $contact) {
            $known[(int) $contact['id']] = true;
        }

        $added = 0;
        foreach ($this->mailPeople($row, $message, $mailbox, (string) $ticket->origin_email, $sender) as $person) {
            $contactId = $this->copiedContact($person['email'], $person['name'], $ticket, $author);
            if ($contactId <= 0 || isset($known[$contactId])) {
                continue;
            }
            if ($ticket->add_contact($contactId, 'SUPPORTCLI', 'external') > 0) {
                $known[$contactId] = true;
                $added++;
            } else {
                dol_syslog(__METHOD__ . ' contact ' . $contactId . ' not added to ticket ' . $ticket->id . ': ' . $ticket->error, LOG_WARNING);
            }
        }

        return $added;
    }

    /**
     * People of a mail: its recipients and copies (and the sender of an answer), never the TMD mailbox, the address the
     * tickets write from, the address left out (the sender of the request) nor a robot; MAX_COPIED_CONTACTS at most
     *
     * @param  object            $row     Row of llx_inbox_mail (from_name, to_text, cc_text)
     * @param  InboxMessage|null $message Mail parsed, null for the recipients kept by Inbox in its index
     * @param  object            $mailbox Mailbox (InboxAccount or its row: id or rowid, email)
     * @param  string            $exclude Address left out: the sender of the request
     * @param  string            $sender  Sender of an answer, empty for the mail of the request
     * @return array<int,array{email:string,name:string}> Addresses in lower case
     */
    public function mailPeople(object $row, $message, object $mailbox, string $exclude, string $sender = ''): array
    {
        $people = $this->recipients($row, $message);
        if ($sender !== '') {
            array_unshift($people, ['email' => $sender, 'name' => (string) ($row->from_name ?? '')]);
        }

        return $this->filterPeople($people, $mailbox, $exclude);
    }

    /**
     * Recipients and copies of a mail
     *
     * @param  object            $row     Row of llx_inbox_mail (to_text, cc_text)
     * @param  InboxMessage|null $message Mail parsed, null for the recipients kept by Inbox in its index
     * @return array<int,array{email:string,name:string}>
     */
    protected function recipients(object $row, $message): array
    {
        if (is_object($message) && (!empty($message->to) || !empty($message->cc))) {
            return array_merge((array) $message->to, (array) $message->cc);
        }

        return self::parseAddressText((string) ($row->to_text ?? '') . ', ' . (string) ($row->cc_text ?? ''));
    }

    /**
     * Addresses of a text (« Name <a@b.c>, "Last, First" <d@e.f>; g@h.i »), the names given kept. Read here, never with
     * a function of Inbox: its classes change from a version to another
     *
     * @param  string $text Text of addresses
     * @return array<int,array{email:string,name:string}> Addresses in lower case, once each, valid ones only
     */
    public static function parseAddressText(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?:"([^"]*)"|([^,;<>"]*?))\s*<\s*([^<>\s,;]+@[^<>\s,;]+)\s*>|([^\s<>,;"\']+@[^\s<>,;"\']+)/u', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $email = strtolower(trim((string) (($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? ''))));
                if ($email === '' || isset($out[$email]) || !isValidEmail($email)) {
                    continue;
                }
                $name        = trim(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? ''));
                $out[$email] = ['email' => $email, 'name' => strpos($name, '@') === false ? $name : ''];
            }
        }

        return array_values($out);
    }

    /**
     * People kept, once each: never the TMD mailbox, the address the tickets write from, the address left out (the
     * sender of the request) nor a robot; MAX_COPIED_CONTACTS at most
     *
     * @param  array<int,array{email:string,name:string}> $people  People
     * @param  object|null                                $mailbox Mailbox (InboxAccount or its row: id or rowid, email)
     * @param  string                                     $exclude Address left out: the sender of the request
     * @return array<int,array{email:string,name:string}> Addresses in lower case
     */
    protected function filterPeople(array $people, ?object $mailbox, string $exclude): array
    {
        $skip   = $this->ownAddresses($mailbox ?? (object) []);
        $skip[] = strtolower(trim($exclude));
        $out    = [];
        foreach ($people as $person) {
            $email = strtolower(trim((string) ($person['email'] ?? '')));
            if ($email === '' || isset($out[$email]) || in_array($email, $skip, true) || !isValidEmail($email) || preg_match('/^(no-?reply|do-?not-?reply|mailer-daemon|postmaster)@/i', $email)) {
                continue;
            }
            if (count($out) >= self::MAX_COPIED_CONTACTS) {
                dol_syslog(__METHOD__ . ' more than ' . self::MAX_COPIED_CONTACTS . ' people, the others are left out', LOG_WARNING);
                break;
            }
            $out[$email] = ['email' => $email, 'name' => trim((string) ($person['name'] ?? ''))];
        }

        return array_values($out);
    }

    /**
     * People the mails of the card go to in copy: the recipients and copies of the mail of the request, then the
     * external contacts of its ticket (come with an answer or added by hand), but the TMD mailbox and the sender
     *
     * @param  Tmd $tmd TMD request
     * @return array<int,array{email:string,name:string}>
     */
    public function requestCopies(Tmd $tmd): array
    {
        $people = [];
        $row    = $this->requestMail($tmd);
        if ($row !== null) {
            $people = $this->recipients($row, null);
        }
        if (!empty($tmd->fk_ticket) && isModEnabled('ticket')) {
            $ticket = new Ticket($this->db);
            if ($ticket->fetch((int) $tmd->fk_ticket) > 0) {
                // The ones a message written from the ticket goes to: its active external contacts (the core 24 prints
                // warnings there, Ticket::listeContact(): never before a redirect)
                ob_start();
                $contacts = $ticket->getInfosTicketExternalContact(1);
                ob_end_clean();
                foreach (is_array($contacts) ? $contacts : [] as $contact) {
                    $people[] = ['email' => (string) $contact['email'], 'name' => dolGetFirstLastname((string) $contact['firstname'], (string) $contact['lastname'])];
                }
            }
        }

        return $this->filterPeople($people, self::configuredMailbox($this->db), (string) $tmd->email_from);
    }

    /**
     * People of a request with their names: its sender, then the people in copy (requestCopies())
     *
     * @param  Tmd $tmd TMD request
     * @return array<int,array{email:string,name:string}>
     */
    public function requestPeople(Tmd $tmd): array
    {
        $row    = $this->requestMail($tmd);
        $sender = ['email' => strtolower(trim((string) $tmd->email_from)), 'name' => $row !== null ? trim((string) $row->from_name) : ''];

        return array_merge([$sender], $this->requestCopies($tmd));
    }

    /**
     * Mail of a request in the index of Inbox (TMD mailbox)
     *
     * @param  Tmd         $tmd TMD request
     * @return object|null      Row of llx_inbox_mail (message_id, from_name, to_text, cc_text)
     */
    protected function requestMail(Tmd $tmd): ?object
    {
        $mailbox = self::configuredMailbox($this->db);
        if ($mailbox === null || empty($tmd->message_id)) {
            return null;
        }
        $row = $this->db->getRow('SELECT message_id, from_name, to_text, cc_text FROM ' . $this->db->prefix() . 'inbox_mail WHERE fk_account = ' . ((int) $mailbox->rowid) . " AND message_id = '" . $this->db->escape((string) $tmd->message_id) . "' ORDER BY rowid ASC");

        return is_object($row) ? $row : null;
    }

    /**
     * Contact of the sender of a request on the thirdparty chosen for him: the contact with his address on it, else a new
     * one (his next mails find the thirdparty by it). Never a second contact when his address is a contact of another
     * thirdparty already
     *
     * @param  Tmd  $tmd   Request
     * @param  int  $socId Thirdparty chosen
     * @param  User $user  User linking
     * @return int         Id of the contact, 0 when none
     */
    public function senderContact(Tmd $tmd, int $socId, User $user): int
    {
        global $conf, $langs;

        $email = strtolower(trim((string) $tmd->email_from));
        if ($socId <= 0 || !isValidEmail($email)) {
            return 0;
        }
        $known = $this->db->getRow('SELECT rowid, fk_soc FROM ' . $this->db->prefix() . 'socpeople WHERE entity IN (' . getEntity('contact') . ") AND LOWER(email) = '" . $this->db->escape($email) . "'"
            . ' ORDER BY (fk_soc = ' . $socId . ') DESC, statut DESC, rowid ASC');
        if (is_object($known)) {
            return (int) $known->fk_soc === $socId ? (int) $known->rowid : 0;
        }
        if (!$user->hasRight('societe', 'contact', 'creer')) {
            return 0;
        }

        // The name he gives in his mail (« Leterrier Karine »), else the start of his address
        $people = $this->requestPeople($tmd);
        $name   = trim((string) ($people[0]['name'] ?? ''), " \t\"'");
        if ($name === '' || strpos($name, '@') !== false) {
            $name = substr($email, 0, (int) strpos($email, '@'));
        }

        $contact               = new Contact($this->db);
        $contact->lastname     = dol_trunc($name, 50, 'right', 'UTF-8', 1);
        $contact->email        = $email;
        $contact->socid        = $socId;
        $contact->statut       = 1;
        $contact->status       = 1;
        $contact->priv         = 0;
        $contact->entity       = $conf->entity;
        $contact->note_private = $langs->transnoentities('TmdContactFromSender', $tmd->ref);
        if ($contact->create($user) <= 0) {
            dol_syslog(__METHOD__ . ' contact of ' . $email . ' not created: ' . $contact->error . ' ' . implode(', ', (array) $contact->errors), LOG_WARNING);
            return 0;
        }

        return (int) $contact->id;
    }

    /**
     * Contact of a person in copy: the known one, else a new one, on the thirdparty with this address, or on the one of
     * the ticket when the address is of the company of the sender of the request, else without thirdparty
     *
     * @param  string $email  Address, lower case
     * @param  string $name   Name given in the mail
     * @param  Ticket $ticket Ticket of the request
     * @param  User   $author User
     * @return int            Id of the contact, 0 when none
     */
    protected function copiedContact(string $email, string $name, Ticket $ticket, User $author): int
    {
        global $conf, $langs;

        [$socId, $contactId] = $this->findSender($email);
        if ($contactId > 0) {
            return $contactId;
        }
        if ($socId <= 0 && !empty($ticket->fk_soc)) {
            $company = dolitmd_company_domain_label($email);
            if ($company !== '' && $company === dolitmd_company_domain_label((string) $ticket->origin_email)) {
                $socId = (int) $ticket->fk_soc;
            }
        }

        // The name as written in the mail (« Leterrier Karine » as « Julien Selame »), else the start of the address
        $name = trim($name, " \t\"'");
        if ($name === '' || strpos($name, '@') !== false) {
            $name = substr($email, 0, (int) strpos($email, '@'));
        }

        $contact               = new Contact($this->db);
        $contact->lastname     = dol_trunc($name, 50, 'right', 'UTF-8', 1);
        $contact->email        = $email;
        $contact->socid        = $socId > 0 ? $socId : 0;
        $contact->statut       = 1;
        $contact->status       = 1;
        $contact->priv         = 0;
        $contact->entity       = $conf->entity;
        $contact->note_private = $langs->transnoentities('TmdContactFromMail', $ticket->ref);
        if ($contact->create($author) <= 0) {
            dol_syslog(__METHOD__ . ' contact of ' . $email . ' not created: ' . $contact->error . ' ' . implode(', ', (array) $contact->errors), LOG_WARNING);
            return 0;
        }

        return (int) $contact->id;
    }

    /**
     * Addresses that are never people in copy: the TMD mailbox and its identities in Inbox, the address the messages of
     * the tickets are written from, the sender of the mails of DoliTMD
     *
     * @param  object   $mailbox Mailbox (InboxAccount or its row: id or rowid, email)
     * @return string[]          Lower case
     */
    protected function ownAddresses(object $mailbox): array
    {
        $list       = [strtolower(trim((string) ($mailbox->email ?? '')))];
        $mailboxIds = array_filter(array_merge([(int) ($mailbox->id ?? $mailbox->rowid ?? 0)], array_map('intval', $this->otherMailboxIds)));
        if ($mailboxIds) {
            $p    = $this->db->prefix();
            $in   = implode(',', array_unique($mailboxIds));
            $rows = $this->db->getRows('SELECT email FROM ' . $p . 'inbox_identity WHERE fk_account IN (' . $in . ') UNION SELECT email FROM ' . $p . 'inbox_account WHERE rowid IN (' . $in . ') LIMIT 500');
            foreach (is_array($rows) ? $rows : [] as $identity) {
                $list[] = strtolower(trim((string) $identity->email));
            }
        }
        if (preg_match_all('/[^\s<>,;"\']+@[^\s<>,;"\']+/', getDolGlobalString('TICKET_NOTIFICATION_EMAIL_FROM') . ' ' . getDolGlobalString('DOLITMD_MAIL_FROM'), $matches)) {
            $list = array_merge($list, array_map('strtolower', $matches[0]));
        }

        return array_values(array_unique(array_filter($list)));
    }

    /**
     * Scheduled job: fetches the mails of the TMD mailbox (Inbox), then makes the ticket and the request of each mail
     * received since the mailbox was chosen that has none yet. Enough by itself: neither the scheduled job of Inbox
     * nor its trigger INBOX_MAIL_RECEIVED are needed. First, the requests without nomeref ID take it from the
     * documents already in their tab Documents, and the requests without category the one of their mail
     *
     * @return int 0 if OK, < 0 if KO
     */
    public function cronCatchUp(): int
    {
        global $conf, $user;

        $filled       = (new Tmd($this->db))->fillMissingSoftwareRefs($user);
        (new Tmd($this->db))->fillMissingCategories();
        (new Tmd($this->db))->fillMissingDocRefs();
        // The invoicing of the requests read on their invoices (an invoice changed without trigger)
        if (isModEnabled('invoice')) {
            Tmd::refreshInvoiceStates($this->db);
        }
        $this->output = '';
        $mailbox      = self::configuredMailbox($this->db);
        if ($mailbox === null) {
            $this->output = 'No TMD mailbox, ' . $filled . ' nomeref ID(s) taken from documents';
            return 0;
        }
        $fetched = $this->syncMailbox((int) $mailbox->rowid);
        $since   = getDolGlobalInt('DOLITMD_INBOX_SINCE');
        $p     = $this->db->prefix();
        $sql   = 'SELECT m.rowid FROM ' . $p . 'inbox_mail AS m';
        $sql  .= ' INNER JOIN ' . $p . 'inbox_folder AS f ON f.rowid = m.fk_folder';
        $sql  .= ' LEFT JOIN ' . $p . 'dolitmd_tmd AS t ON t.message_id = m.message_id AND t.entity = ' . ((int) $conf->entity);
        $sql  .= ' LEFT JOIN ' . $p . 'dolitmd_tmd_reply AS r ON r.message_id = m.message_id AND r.entity = ' . ((int) $conf->entity);
        $sql  .= ' WHERE m.fk_account = ' . ((int) $mailbox->rowid) . " AND f.role = 'inbox' AND t.rowid IS NULL AND r.rowid IS NULL AND m.message_id IS NOT NULL";
        // Never kept as requests (handleMail()): left out here, so that they never take the place of the others
        $sql  .= " AND LOWER(COALESCE(m.from_email, '')) <> '" . $this->db->escape(strtolower((string) $mailbox->email)) . "'";
        $sql  .= " AND LOWER(COALESCE(m.from_email, '')) NOT LIKE 'mailer-daemon@%' AND LOWER(COALESCE(m.from_email, '')) NOT LIKE 'postmaster@%'";
        // Only the mails received since the mailbox was chosen: never the history of the mailbox
        $sql  .= " AND m.date_received >= '" . $this->db->idate($since > 0 ? $since : dol_now()) . "'";
        $sql  .= ' ORDER BY m.date_received ASC LIMIT 50';
        $rows  = $this->db->getRows($sql);
        if (!is_array($rows) || empty($rows)) {
            $this->output = $fetched . ', 0 request, ' . $filled . ' nomeref ID(s) taken from documents';
            return 0;
        }

        $mailbox->id = (int) $mailbox->rowid;
        $created     = $this->handleReceived($mailbox, array_map(static function ($r) {
            return (int) $r->rowid;
        }, $rows), $user);
        $this->output = $fetched . ', ' . $created . ' request(s) created, ' . $filled . ' nomeref ID(s) taken from documents' . ($this->errors ? ', errors: ' . implode(', ', $this->errors) : '');

        return $this->errors ? -1 : 0;
    }

    /**
     * Fetch the new mails of the TMD mailbox now: its inbox and sent folders, as the first phase of the scheduled job
     * of Inbox. A failure does not stop the job: the mails already fetched are handled anyway
     *
     * @param  int    $mailboxId Mailbox of Inbox
     * @return string            What was done, for the output of the job
     */
    protected function syncMailbox(int $mailboxId): string
    {
        if (!dol_include_once('/inbox/class/inboxaccount.class.php') || !dol_include_once('/inbox/class/inboxsync.class.php') || !class_exists('InboxSync')) {
            return 'mailbox not fetched (Inbox missing)';
        }
        try {
            $account = new InboxAccount($this->db);
            if ($account->fetch($mailboxId) <= 0) {
                return 'mailbox not fetched (not found)';
            }
            $sync   = new InboxSync($this->db);
            $result = $sync->run($account, microtime(true) + 30, ['phase' => 1]);
            if ($result < 0) {
                dol_syslog(__METHOD__ . ' mailbox ' . $mailboxId . ' not fetched: ' . $sync->error, LOG_WARNING);
                return 'mailbox not fetched: ' . $sync->error;
            }

            return $result > 0 ? ((int) ($sync->stats['new'] ?? 0)) . ' new mail(s) fetched' : 'mailbox not fetched now (busy or waiting after an error)';
        } catch (Throwable $e) {
            dol_syslog(__METHOD__ . ' mailbox ' . $mailboxId . ' not fetched: ' . $e->getMessage(), LOG_ERR);
            return 'mailbox not fetched: ' . $e->getMessage();
        }
    }

    /**
     * Thirdparty and contact of the sender: a thirdparty with this address, else the thirdparty of a contact with it
     *
     * @param  string $email Address of the sender
     * @return int[]         [thirdparty id, contact id], 0 when not found
     */
    public function findSender(string $email): array
    {
        if ($email === '' || !isValidEmail($email)) {
            return [0, 0];
        }
        $p     = $this->db->prefix();
        $email = $this->db->escape($email);

        $socId = 0;
        if (isModEnabled('societe')) {
            $soc   = $this->db->getRow('SELECT rowid FROM ' . $p . "societe WHERE entity IN (" . getEntity('societe') . ") AND LOWER(email) = '" . $email . "' ORDER BY status DESC, rowid ASC");
            $socId = is_object($soc) ? (int) $soc->rowid : 0;
        }

        // A contact of the thirdparty found first, an active one, the oldest one
        $contact   = $this->db->getRow('SELECT rowid, fk_soc FROM ' . $p . "socpeople WHERE entity IN (" . getEntity('contact') . ") AND LOWER(email) = '" . $email . "' ORDER BY " . ($socId > 0 ? '(fk_soc = ' . $socId . ') DESC, ' : '') . 'statut DESC, rowid ASC');
        $contactId = is_object($contact) ? (int) $contact->rowid : 0;
        if ($socId <= 0 && is_object($contact) && (int) $contact->fk_soc > 0) {
            $socId = (int) $contact->fk_soc;
        }

        return [$socId, $contactId];
    }

    /**
     * Thirdparty of a sender no thirdparty nor contact has the address of: the one of its previous requests (linked by
     * hand since), else the only thirdparty whose address or contacts are of its company domain (never a mail
     * provider: gmail...). Several thirdparties of the domain (the sites of one customer): none, chosen by hand
     *
     * @param  string $email Address of the sender
     * @return int           Thirdparty, 0 when none
     */
    public function guessThirdparty(string $email): int
    {
        $email = strtolower(trim($email));
        if ($email === '' || !isValidEmail($email) || !isModEnabled('societe')) {
            return 0;
        }
        $p        = $this->db->prefix();
        $previous = $this->db->getRow('SELECT fk_soc FROM ' . $p . "dolitmd_tmd WHERE entity IN (" . getEntity('tmd') . ") AND LOWER(email_from) = '" . $this->db->escape($email) . "'"
            . ' AND fk_soc > 0 AND status >= 0 ORDER BY rowid DESC');
        if (is_object($previous)) {
            return (int) $previous->fk_soc;
        }

        require_once __DIR__ . '/../lib/dolitmd.lib.php';
        $domain = substr((string) strrchr($email, '@'), 1);
        if ($domain === '' || dolitmd_company_domain_label($email) === '') {
            return 0;
        }
        $like = "LIKE '%@" . $this->db->escape($this->db->escapeforlike($domain)) . "'";
        $rows = $this->db->getRows('SELECT DISTINCT s.rowid FROM ' . $p . 'societe AS s LEFT JOIN ' . $p . 'socpeople AS c ON c.fk_soc = s.rowid AND c.statut = 1'
            . ' WHERE s.entity IN (' . getEntity('societe') . ') AND s.status = 1 AND (LOWER(s.email) ' . $like . ' OR LOWER(c.email) ' . $like . ') LIMIT 2');

        return is_array($rows) && count($rows) === 1 ? (int) $rows[0]->rowid : 0;
    }

    /**
     * User creating the ticket: the one running the synchronisation, else the person the tickets are assigned to
     *
     * @param  User      $user User running the synchronisation
     * @return User|null
     */
    protected function author(User $user): ?User
    {
        if ($user->id > 0) {
            return $user;
        }
        $assignees = self::assignUserIds($this->db);
        if (!empty($assignees)) {
            $author = new User($this->db);
            if ($author->fetch($assignees[0]) > 0) {
                return $author;
            }
        }

        return null;
    }

    /**
     * Mail parsed, read by Inbox in its cache or on the mail server
     *
     * @param  string            $mailboxEmail Address of the mailbox
     * @param  string            $messageId    Message-ID
     * @param  User              $user         User asking
     * @param  bool              $system       Read by the scheduled job; false: with the rights of the user in Inbox
     * @return InboxMessage|null
     */
    protected function readMessage(string $mailboxEmail, string $messageId, User $user, bool $system = true)
    {
        if ($mailboxEmail === '' || $messageId === '' || !dol_include_once('/inbox/class/inbox.class.php') || !class_exists('Inbox')) {
            return null;
        }
        $inbox   = new Inbox($this->db);
        $message = $inbox->getMessage($mailboxEmail, $messageId, $user, 'dolitmd', $system);
        if ($message === null) {
            dol_syslog(__METHOD__ . ' mail ' . $messageId . ' not read: ' . $inbox->error, LOG_WARNING);
        }

        return $message;
    }

    /**
     * Ticket of the mail, assigned to the person of the setup, the contact of the sender added
     *
     * @param  object                $row       Row of llx_inbox_mail
     * @param  InboxMessage|null     $message   Mail parsed
     * @param  string                $subject   Subject
     * @param  string                $sender    Address of the sender
     * @param  int                   $socId     Thirdparty
     * @param  int                   $contactId Contact
     * @param  int                   $dateMail  Date of the mail
     * @param  User                  $author    User creating
     * @param  bool                  $notify    False: never the mail « New ticket » to the customer (request by air or by sea)
     * @return Ticket|null
     */
    protected function createTicket(object $row, $message, string $subject, string $sender, int $socId, int $contactId, int $dateMail, User $author, bool $notify = true): ?Ticket
    {
        global $conf, $langs;

        $ticket = new Ticket($this->db);

        $thirdparty = null;
        if ($socId > 0) {
            $thirdparty = new Societe($this->db);
            if ($thirdparty->fetch($socId) <= 0) {
                $thirdparty = null;
            }
        }

        $ticket->ref            = $ticket->getDefaultRef($thirdparty);
        $ticket->subject        = dol_trunc($subject, 255, 'right', 'UTF-8', 1);
        $ticket->message        = $this->bodyText($message, (string) $row->snippet);
        $ticket->type_code      = getDolGlobalString('MAIN_EMAILCOLLECTOR_TICKET_TYPE_CODE', (string) dol_getIdFromCode($this->db, 1, 'c_ticket_type', 'use_default', 'code', 1));
        $ticket->category_code  = getDolGlobalString('MAIN_EMAILCOLLECTOR_TICKET_CATEGORY_CODE', (string) dol_getIdFromCode($this->db, 1, 'c_ticket_category', 'use_default', 'code', 1));
        $ticket->severity_code  = getDolGlobalString('MAIN_EMAILCOLLECTOR_TICKET_SEVERITY_CODE', (string) dol_getIdFromCode($this->db, 1, 'c_ticket_severity', 'use_default', 'code', 1));
        $ticket->origin_email   = $sender !== '' ? $sender : null;
        $ticket->fk_soc         = $socId > 0 ? $socId : 0;
        $ticket->fk_user_create = $author->id;
        $ticket->datec          = dol_now();
        $ticket->email_msgid    = (string) $row->message_id;
        $ticket->email_date     = $dateMail;
        $ticket->entity         = $conf->entity;
        $ticket->notify_tiers_at_create = $notify ? getDolGlobalInt('TICKET_CHECK_NOTIFY_THIRDPARTY_AT_CREATION') : 0;

        // Several people: the first one is « Assigned to » of the ticket, all of them are its support users (tab Contacts)
        $assignees = self::assignUserIds($this->db);
        if (!empty($assignees)) {
            $ticket->fk_user_assign = $assignees[0];
            $ticket->status         = Ticket::STATUS_ASSIGNED;
        }
        if (empty($ticket->fk_user_assign)) {
            $ticket->status = Ticket::STATUS_NOT_READ;
        }

        $ticket->context['actionmsg']  = $langs->transnoentities('TmdTicketFromMail', $sender);
        $ticket->context['actionmsg2'] = $langs->transnoentities('TmdTicketFromMail', $sender);
        if ($contactId > 0) {
            $ticket->context['contact_id'] = $contactId;
        }

        // The mail « New ticket » of the module Ticket goes to the address of DoliTMD when one is set: the module Ticket
        // has a single address for every ticket of Dolibarr, whatever module creates it. Its own way for the automatic
        // copy (MAIN_MAIL_AUTOCOPY_TO): the setting changed for the time of the creation only. Same for its sender
        require_once __DIR__ . '/tmdmailer.class.php';
        $notifyTo = getDolGlobalString('DOLITMD_TICKET_NOTIFICATION_EMAIL_TO');
        $globalTo = getDolGlobalString('TICKET_NOTIFICATION_EMAIL_TO');
        if ($notifyTo !== '') {
            $conf->global->TICKET_NOTIFICATION_EMAIL_TO = $notifyTo;
        }
        try {
            $created = TmdMailer::withTicketSender(static function () use ($ticket, $author) {
                return $ticket->create($author);
            });
        } finally {
            if ($notifyTo !== '') {
                $conf->global->TICKET_NOTIFICATION_EMAIL_TO = $globalTo;
            }
        }
        if ($created <= 0) {
            $this->error  = $ticket->error;
            $this->errors = array_merge($this->errors, (array) $ticket->errors);
            dol_syslog(__METHOD__ . ' ticket of mail ' . ((int) $row->rowid) . ' not created: ' . $ticket->error . ' ' . implode(', ', (array) $ticket->errors), LOG_ERR);
            return null;
        }

        if ($contactId > 0 && $ticket->add_contact($contactId, 'SUPPORTCLI', 'external') < 0) {
            dol_syslog(__METHOD__ . ' contact ' . $contactId . ' not added to ticket ' . $ticket->id . ': ' . $ticket->error, LOG_WARNING);
        }
        // The other people assigned: support users of the ticket too (the first one is added by Ticket::create())
        foreach (array_slice($assignees, 1) as $userId) {
            if ($ticket->add_contact($userId, 'SUPPORTTEC', 'internal') < 0) {
                dol_syslog(__METHOD__ . ' user ' . $userId . ' not added to ticket ' . $ticket->id . ': ' . $ticket->error, LOG_WARNING);
            }
        }

        return $ticket;
    }

    /**
     * Text of the mail for the ticket: its text part, else its HTML part as text, else the start kept by Inbox
     *
     * @param  InboxMessage|null $message Mail parsed
     * @param  string            $snippet Start of the mail kept in the index of Inbox
     * @return string
     */
    protected function bodyText($message, string $snippet): string
    {
        $text = '';
        if (is_object($message)) {
            $text = trim((string) $message->bodyText);
            if ($text === '' && trim((string) $message->bodyHtml) !== '') {
                $html = preg_replace('/<(br|\/p|\/div|\/li|\/tr|\/h[1-6])\b[^>]*>/i', "\n", (string) $message->bodyHtml);
                $text = trim(html_entity_decode(dol_string_nohtmltag($html, 0), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        if ($text === '') {
            $text = trim($snippet);
        }
        // Lines in a row without end: three at most
        $text = preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $text));

        return dol_trunc($text, 30000, 'right', 'UTF-8', 1);
    }

    /**
     * Attachments of the mail in the documents of the ticket (never an executable file as such, never overwriting)
     *
     * @param  Ticket            $ticket  Ticket
     * @param  InboxMessage|null $message Mail parsed
     * @param  int               $eventId Message of the ticket of an answer, 0 for the mail of the request
     * @return int                        Files saved
     */
    protected function saveAttachments(Ticket $ticket, $message, int $eventId = 0): int
    {
        global $conf;

        if (!is_object($message) || !method_exists($message, 'getFileAttachments')) {
            return 0;
        }
        $files = $message->getFileAttachments();
        if (empty($files)) {
            return 0;
        }

        $baseDir = $conf->ticket->multidir_output[$ticket->entity ?? $conf->entity] ?? $conf->ticket->dir_output;
        $dir     = $baseDir . '/' . dol_sanitizeFileName($ticket->ref);
        if (dol_mkdir($dir) < 0) {
            return 0;
        }

        $saved = 0;
        foreach ($files as $file) {
            $name = dol_sanitizeFileName((string) ($file['name'] ?? ''));
            if ($name === '' || $name === '.' || $name === '..') {
                $name = 'attachment-' . ($saved + 1);
            }
            if (isAFileWithExecutableContent($name)) {
                $name .= '.noexe';
            }
            $target = $dir . '/' . $name;
            for ($i = 2; file_exists($target); $i++) {
                $target = $dir . '/' . pathinfo($name, PATHINFO_FILENAME) . '-' . $i . (pathinfo($name, PATHINFO_EXTENSION) !== '' ? '.' . pathinfo($name, PATHINFO_EXTENSION) : '');
            }
            if (file_put_contents($target, (string) $file['content']) === false) {
                continue;
            }
            dolChmod($target);
            addFileIntoDatabaseIndex($dir, basename($target), '', 'uploaded', 0, $ticket);
            // The file knows its message (as the files of a message written from the ticket): shown under it, and taken
            // with it when the message becomes a request of its own
            if ($eventId > 0) {
                $this->db->query('UPDATE ' . $this->db->prefix() . 'ecm_files SET agenda_id = ' . $eventId . " WHERE filepath = '" . $this->db->escape(trim((string) preg_replace('/^' . preg_quote(DOL_DATA_ROOT, '/') . '/', '', $dir), '/\\')) . "'"
                    . " AND filename = '" . $this->db->escape(basename($target)) . "' AND entity IN (" . getEntity('ecmfiles') . ')');
            }
            $saved++;
        }

        return $saved;
    }

    /**
     * The mail linked to the ticket in Inbox: it shows in the tab « Mails » of the ticket
     *
     * @param  object $row    Row of llx_inbox_mail
     * @param  Ticket $ticket Ticket
     * @return void
     */
    public function linkMail(object $row, Ticket $ticket): void
    {
        if (!dol_include_once('/inbox/class/inboxmailref.class.php') || !dol_include_once('/inbox/class/inboxlink.class.php') || !class_exists('InboxLink')) {
            return;
        }
        $mailrefs  = new InboxMailRef($this->db);
        $mailrefId = $mailrefs->fetchOrCreate($row);
        if ($mailrefId > 0) {
            $links = new InboxLink($this->db);
            if ($links->link($mailrefId, 'ticket', (int) $ticket->id, null, 'dolitmd') < 0) {
                dol_syslog(__METHOD__ . ' mail not linked to ticket ' . $ticket->id . ': ' . $links->error, LOG_WARNING);
            }
        }
    }

    /**
     * The mail no longer linked to a ticket in Inbox (a message taken out of the thread of a request): only the link
     * made by DoliTMD. Nothing when the version of Inbox cannot do it
     *
     * @param  object $row      Row of llx_inbox_mail
     * @param  int    $ticketId Ticket
     * @return void
     */
    public function unlinkMail(object $row, int $ticketId): void
    {
        if (!dol_include_once('/inbox/class/inboxmailref.class.php') || !dol_include_once('/inbox/class/inboxlink.class.php') || !class_exists('InboxLink')
            || !method_exists('InboxMailRef', 'fetchOrCreate') || !method_exists('InboxLink', 'listFor') || !method_exists('InboxLink', 'unlink')) {
            return;
        }
        $mailrefId = (new InboxMailRef($this->db))->fetchOrCreate($row);
        if ($mailrefId <= 0) {
            return;
        }
        $links = new InboxLink($this->db);
        foreach ((array) $links->listFor([$mailrefId]) as $link) {
            if (($link['type'] ?? '') === 'ticket' && (int) ($link['element'] ?? 0) === $ticketId && ($link['origin'] ?? '') === 'dolitmd') {
                $links->unlink((int) $link['id']);
            }
        }
    }

    /**
     * Row of the index of Inbox of a mail, by its Message-ID (the copy of the TMD mailbox first)
     *
     * @param  string      $messageId Message-ID
     * @return object|null            Row of llx_inbox_mail, as handleMail() reads it
     */
    public function mailRow(string $messageId): ?object
    {
        if (trim($messageId) === '' || !isModEnabled('inbox')) {
            return null;
        }
        $mailbox = self::configuredMailbox($this->db);
        $row     = $this->db->getRow('SELECT rowid, fk_account, message_id, in_reply_to, refs, date_mail, date_received, from_email, from_name, to_text, cc_text, subject, snippet, requester_email FROM '
            . $this->db->prefix() . "inbox_mail WHERE message_id = '" . $this->db->escape($messageId) . "'"
            . ' ORDER BY ' . ($mailbox !== null ? '(fk_account = ' . ((int) $mailbox->rowid) . ') DESC, ' : '') . 'rowid ASC');

        return is_object($row) ? $row : null;
    }

    /**
     * Request a mail is in: the one it created, else the one it was added to (an answer, a mail linked from Inbox, the
     * first mail of a request merged into it). A request merged into another one gives that one; a mail left out by the
     * scheduled job, or of a request deleted, is in none
     *
     * @param  string $messageId Message-ID of the mail
     * @return int               Id of the request, 0 when none
     */
    public function requestOfMail(string $messageId): int
    {
        $messageId = trim($messageId);
        if ($messageId === '') {
            return 0;
        }
        $escaped = "'" . $this->db->escape($messageId) . "'";
        $found   = $this->liveRequest('message_id = ' . $escaped);
        if ($found > 0) {
            return $found;
        }

        return $this->liveRequest('rowid IN (SELECT r.fk_tmd FROM ' . $this->db->prefix() . 'dolitmd_tmd_reply AS r WHERE r.message_id = ' . $escaped . ' AND r.fk_tmd > 0 AND r.entity IN (' . getEntity('tmd') . '))');
    }

    /**
     * A mail of Inbox added by hand to a request (« Link to a TMD request » in Inbox), as an answer received: a message
     * of its ticket at the date of the mail, its attachments, its people in copy made contacts of the ticket, the mail
     * linked to the ticket in Inbox. A mail of any mailbox the user reads, read with his rights; the answers to it then
     * go to this request. A mail already in a request stays there: two requests are merged from the list
     *
     * @param  Tmd    $tmd  Request
     * @param  object $row  Row of llx_inbox_mail (as mailRow() reads it, and fk_account)
     * @param  User   $user User linking
     * @return int          1 when added, 0 when already in this request, < 0 on error (key of language in $this->error)
     */
    public function attachMail(Tmd $tmd, object $row, User $user): int
    {
        global $langs;

        $this->error = '';
        $messageId   = trim((string) ($row->message_id ?? ''));
        if ($messageId === '') {
            $this->error = 'TmdInboxMailWithoutId';
            return -1;
        }
        if ($tmd->id <= 0 || (int) $tmd->status < 0) {
            $this->error = 'TmdInboxChooseRequest';
            return -1;
        }
        $current = $this->requestOfMail($messageId);
        if ($current === (int) $tmd->id) {
            return 0;
        }
        if ($current > 0) {
            $this->error = 'TmdInboxMailInOtherRequest';
            return -1;
        }

        $p       = $this->db->prefix();
        $account = $this->db->getRow('SELECT rowid, email FROM ' . $p . 'inbox_account WHERE rowid = ' . ((int) ($row->fk_account ?? 0)));
        if (!is_object($account)) {
            $this->error = 'TmdInboxMailNotFound';
            return -1;
        }
        // A mail left out by the scheduled job (an answer with the TMD mailbox in copy only) is kept now
        $this->db->query('DELETE FROM ' . $p . "dolitmd_tmd_reply WHERE message_id = '" . $this->db->escape($messageId) . "' AND fk_tmd = 0 AND entity IN (" . getEntity('tmd') . ')');

        $langs->load('dolitmd@dolitmd');
        $sender   = strtolower(trim((string) (($row->requester_email ?? '') ?: ($row->from_email ?? ''))));
        $dateMail = !empty($row->date_received) ? (int) $this->db->jdate($row->date_received) : (!empty($row->date_mail) ? (int) $this->db->jdate($row->date_mail) : dol_now());
        $message  = $this->readMessage((string) $account->email, $messageId, $user, false);
        // Neither the TMD mailbox nor the mailbox of the mail (the one of the user) become people in copy
        $mailbox               = self::configuredMailbox($this->db) ?? $account;
        $this->otherMailboxIds = [(int) $account->rowid];
        try {
            $added = $this->appendReply((int) $tmd->id, $row, $message, $sender, $dateMail, $user, $mailbox, $langs->transnoentities('TmdInboxMailFrom', $sender));
        } finally {
            $this->otherMailboxIds = [];
        }
        if (!$added) {
            $this->error = 'TmdInboxLinkError';
            return -1;
        }
        dol_syslog(__METHOD__ . ' mail ' . ((int) $row->rowid) . ' added to request ' . $tmd->id . ' by user ' . $user->id, LOG_INFO);

        return 1;
    }

    /**
     * An address of the TMD mailbox: the mailbox and its identities, the address the tickets write from, the sender of
     * the mails of DoliTMD. Its mails in the thread of a request are already messages of the ticket (sent from the card)
     *
     * @param  string $email Address
     * @return bool
     */
    public function isTmdAddress(string $email): bool
    {
        $email = strtolower(trim($email));

        return $email !== '' && in_array($email, $this->ownAddresses(self::configuredMailbox($this->db) ?? (object) []), true);
    }
}
