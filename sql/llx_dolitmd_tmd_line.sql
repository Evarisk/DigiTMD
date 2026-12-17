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

-- Product lines of a request sent by the public form, one per reference: what the customer declared (UN number, kind,
-- energy in Wh or lithium in g, packages, weights). Read again by the form to tell the energy a reference usually has
CREATE TABLE llx_dolitmd_tmd_line(
	rowid         integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity        integer DEFAULT 1 NOT NULL,
	fk_tmd        integer NOT NULL,
	ref           varchar(64) NOT NULL,
	un            varchar(4),
	kind          varchar(16),
	energy        double(24,8),
	per_package   integer,
	packages      integer,
	net_weight    double(24,8),
	gross_weight  double(24,8),
	date_creation datetime NOT NULL
) ENGINE=innodb;
