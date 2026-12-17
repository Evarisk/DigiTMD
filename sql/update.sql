-- Copyright (C) 2026 EVARISK <technique@evarisk.com>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

-- Category of a request: ADR (road), IATA (air) or IMDG (sea). Its index here, after the column: the .key.sql files run
-- before this one, on a table still without it
ALTER TABLE llx_dolitmd_tmd ADD COLUMN category varchar(8) AFTER label;
ALTER TABLE llx_dolitmd_tmd ADD INDEX idx_dolitmd_tmd_category (category);

-- Date of reception of the requests made by hand (card, API) before it was filled at their creation: the day they were
-- made, as the statistics count them, so the filters of the list on the period of reception find them
UPDATE llx_dolitmd_tmd SET date_mail = date_creation WHERE date_mail IS NULL;

-- Subcontracting apart from the state (a request may be subcontracted, done and invoiced), with its subcontractor, its
-- number and its cost; what the customer reads on the invoice to find its request: number of the document, purchase
-- order, destination
ALTER TABLE llx_dolitmd_tmd ADD COLUMN subcontracted smallint DEFAULT 0 NOT NULL AFTER fk_user_done;
ALTER TABLE llx_dolitmd_tmd ADD COLUMN fk_subcontractor integer AFTER subcontracted;
ALTER TABLE llx_dolitmd_tmd ADD COLUMN subcontractor_ref varchar(64) AFTER fk_subcontractor;
ALTER TABLE llx_dolitmd_tmd ADD COLUMN subcontractor_cost double(24,8) AFTER subcontractor_ref;
ALTER TABLE llx_dolitmd_tmd ADD COLUMN doc_ref varchar(32) AFTER software_ref;
ALTER TABLE llx_dolitmd_tmd ADD COLUMN order_ref varchar(64) AFTER doc_ref;
ALTER TABLE llx_dolitmd_tmd ADD COLUMN destination varchar(128) AFTER order_ref;
ALTER TABLE llx_dolitmd_tmd ADD INDEX idx_dolitmd_tmd_subcontracted (subcontracted);

-- Former state « Subcontracted » (3): the tick, the request done (handed to the subcontractor, its ticket closed), by
-- nobody of ours
UPDATE llx_dolitmd_tmd SET subcontracted = 1, status = 1, done = 1, date_done = COALESCE(date_done, tms), fk_user_done = NULL WHERE status = 3;
-- Former state « Invoiced » (2): done; its invoicing is read on its invoice (Tmd::refreshInvoiceStates, run by init())
UPDATE llx_dolitmd_tmd SET status = 1 WHERE status = 2;
-- Ticked « invoiced » by hand, without invoice: kept invoiced (4), never invoiced again
UPDATE llx_dolitmd_tmd SET invoiced = 4 WHERE invoiced = 1 AND (fk_facture IS NULL OR fk_facture = 0);

-- Mails of the card (« message to the customer », « request done »): the words of closing with the name of the company
-- removed, the signature of the identity of Inbox that sends ends them. Only the line as the module wrote it: the rest of
-- the template, and a line changed by hand, kept
UPDATE llx_c_email_templates SET content = REPLACE(content, '<p>Cordialement,<br>__MYCOMPANY_NAME__</p>', '') WHERE type_template = 'dolitmd_tmd' AND label IN ('(TmdMailMessageTemplate)', '(TmdMailDoneTemplate)') AND INSTR(content, '<p>Cordialement,<br>__MYCOMPANY_NAME__</p>') > 0;
