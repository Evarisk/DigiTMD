/* Copyright (C) 2026 EVARISK <technique@evarisk.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    js/modules/publicrequest.js
 * \ingroup dolitmd
 * \brief   Public form of a DGD request (public/tmd/request.php): only the fields needed shown (the battery fields
 *          for a lithium battery, contained or packed for an equipment, the pallets when there are
 *          some), product lines added and removed, the packages of each line on each pallet, the warnings (outside
 *          Europe, an energy other than the usual one of the reference, a weight per battery too high, a gross weight
 *          equal to the net one, packages not on the pallets; a gross weight under the net one refused), the requester and the
 *          addresses remembered by the browser, files too big for the server refused before sending, sent once
 */

'use strict';

/**
 * Init publicrequest JS
 *
 * @type {Object}
 */
window.dolitmd.publicrequest = {};

/**
 * Keys of the browser: the requester, the addresses already used
 *
 * @type {Object}
 */
window.dolitmd.publicrequest.storage = {requester: 'dolitmd-public-request-requester', book: 'dolitmd-public-request-addresses'};

/**
 * Addresses kept at most
 *
 * @type {Number}
 */
window.dolitmd.publicrequest.bookSize = 20;

/**
 * UN numbers of the lithium batteries: ion (Wh) or metal (g), and the ones of an equipment
 *
 * @type {Object}
 */
window.dolitmd.publicrequest.batteries = {3480: 'ion', 3481: 'ion', 3090: 'metal', 3091: 'metal'};
window.dolitmd.publicrequest.equipment = ['3481', '3091'];

/**
 * Publicrequest init: only on the page of the form
 *
 * @returns {void}
 */
window.dolitmd.publicrequest.init = function() {
  const $form = $('[data-dolitmd-request]');
  if (!$form.length) {
    return;
  }
  const pr = window.dolitmd.publicrequest;
  pr.event($form);
  pr.restore($form);
  pr.fillBooks($form);
  $form.find('[data-goods-line]').each(function() {
    pr.syncLine($(this));
  });
  pr.renumber($form);
  pr.syncParties($form);
  pr.syncPallets($form, true);
  $form.find('[data-goods-line]').each(function() {
    pr.lookup($form, $(this));
  });
};

/**
 * Events of the form
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.event = function($form) {
  const pr = window.dolitmd.publicrequest;
  $form.on('click', '[data-goods-add]', function() {
    pr.addLine($form);
  });
  $form.on('click', '[data-goods-remove]', function() {
    $(this).closest('[data-goods-line]').remove();
    pr.renumber($form);
    pr.syncPallets($form);
  });
  $form.on('change', '[data-line-ref]', function() {
    pr.lookup($form, $(this).closest('[data-goods-line]'));
  });
  $form.on('input change', '[data-line-energy], [data-line-per-package], [data-line-net], [data-line-gross], [data-equipment-only] input, [name$="[kind]"], [name$="[special][]"]', function() {
    pr.checkLine($form, $(this).closest('[data-goods-line]'));
  });
  $form.on('input change', '[data-line-un]', function() {
    pr.syncLine($(this).closest('[data-goods-line]'));
    pr.checkLine($form, $(this).closest('[data-goods-line]'));
  });
  $form.on('input change', '[data-line-ref]', function() {
    pr.syncPallets($form);
  });
  $form.on('input change', '[data-line-packages]', function() {
    pr.syncPallets($form);
  });
  $form.on('change', '[data-destination]', function() {
    pr.syncParties($form);
  });
  $form.on('change', '[data-address-book]', function() {
    pr.useAddress($(this));
  });
  $form.on('change input', '[data-palletized], [data-pallets-count]', function() {
    pr.syncPallets($form);
  });
  $form.on('input', '[data-split-cell]', function() {
    pr.checkSplit($form);
  });
  $form.on('change', 'input[type="file"]', function() {
    pr.checkFiles($form);
  });
  $form.on('submit', function(event) {
    // Files too big: never sent, PHP would drop the whole form
    if (!pr.checkFiles($form)) {
      event.preventDefault();
      $form.find('[data-file-error]').first().closest('.dolitmd-request__field').find('input[type="file"]').trigger('focus');
      return;
    }
    pr.remember($form);
    // Sent once: the files may take a while
    $form.find('[data-request-submit]').prop('disabled', true).addClass('is-sending');
  });
};

/**
 * Show a block and use its fields, or hide it and leave its fields out of the form (not required, not sent)
 *
 * @param   {jQuery}  $block Block
 * @param   {Boolean} show   Shown
 * @returns {void}
 */
window.dolitmd.publicrequest.toggle = function($block, show) {
  $block.prop('hidden', !show);
  $block.find('input, select, textarea').prop('disabled', !show);
};

/**
 * A new product line, from the model of the page, its fields named by its key
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.addLine = function($form) {
  const pr    = window.dolitmd.publicrequest;
  const $list = $form.find('[data-goods-list]');
  const max   = parseInt($list.data('goods-max'), 10) || 20;
  if ($list.children('[data-goods-line]').length >= max) {
    return;
  }
  const html  = $form.find('[data-goods-template]').html();
  const $line = $(html.replace(/__key__/g, String(Date.now())));
  $list.append($line);
  pr.syncLine($line);
  pr.renumber($form);
  pr.syncPallets($form);
  $line.find('input').first().trigger('focus');
};

/**
 * Numbers of the lines, and their button « remove » only when there are several
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.renumber = function($form) {
  const $lines = $form.find('[data-goods-list] [data-goods-line]');
  $lines.each(function(i) {
    $(this).find('[data-goods-number]').text(i + 1);
  });
  $lines.find('[data-goods-remove]').prop('hidden', $lines.length < 2);
};

/**
 * The fields of a line its UN number needs: kind and energy for a lithium battery (Wh for the ion, g of lithium for
 * the metal), contained in or packed with for an equipment
 *
 * @param   {jQuery} $line Line
 * @returns {void}
 */
window.dolitmd.publicrequest.syncLine = function($line) {
  const pr   = window.dolitmd.publicrequest;
  const un   = String($line.find('[data-line-un]').val() || '').replace(/\D/g, '');
  const type = pr.batteries[un] || '';
  $line.find('[data-battery-only]').each(function() {
    pr.toggle($(this), type !== '');
  });
  if (type !== '') {
    const $label = $line.find('[data-energy-label]');
    const $unit  = $line.find('[data-energy-unit]');
    $label.text($label.data('label-' + type));
    $unit.text($unit.data('unit-' + type));
  }
  pr.toggle($line.find('[data-equipment-only]'), pr.equipment.indexOf(un) !== -1);
};

/**
 * Energies of the references already asked for, by reference: read once each (public/tmd/reference.php)
 *
 * @type {Object}
 */
window.dolitmd.publicrequest.known = {};

/**
 * A number typed, the comma taken as the decimal point
 *
 * @param   {*}      value Value typed
 * @returns {Number}       NaN when it is not a number
 */
window.dolitmd.publicrequest.number = function(value) {
  const text = String(value || '').replace(/\s/g, '').replace(',', '.');
  return text === '' ? NaN : Number(text);
};

/**
 * The energy a reference usually has, read once, then the line checked again
 *
 * @param   {jQuery} $form Form
 * @param   {jQuery} $line Line
 * @returns {void}
 */
window.dolitmd.publicrequest.lookup = function($form, $line) {
  const pr  = window.dolitmd.publicrequest;
  const ref = String($line.find('[data-line-ref]').val() || '').trim().toUpperCase();
  if (ref === '' || pr.known[ref] !== undefined) {
    pr.checkLine($form, $line);
    return;
  }
  pr.known[ref] = null;
  $.getJSON($form.data('reference-url'), {ref: ref}).done(function(data) {
    pr.known[ref] = data && data.energy ? Number(data.energy) : null;
  }).always(function() {
    pr.checkLine($form, $line);
  });
};

/**
 * Words under a line, never a block, except a gross weight under the net one: an energy other than the usual one of the
 * reference, a weight per battery too high (a battery alone weighs a few kilos at most; not for the batteries contained
 * in an equipment), a gross weight equal to the net one (the packaging forgotten)
 *
 * @param   {jQuery} $form Form
 * @param   {jQuery} $line Line
 * @returns {void}
 */
window.dolitmd.publicrequest.checkLine = function($form, $line) {
  const pr       = window.dolitmd.publicrequest;
  const format   = function(value) {
    return String(Math.round(value * 100) / 100).replace('.', ',');
  };
  const un       = String($line.find('[data-line-un]').val() || '').replace(/\D/g, '');
  const battery  = pr.batteries[un] !== undefined;
  const ref      = String($line.find('[data-line-ref]').val() || '').trim().toUpperCase();
  const energy   = pr.number($line.find('[data-line-energy]').val());
  const perPack  = parseInt($line.find('[data-line-per-package]').val(), 10) || 0;
  const net      = pr.number($line.find('[data-line-net]').val());
  const $gross   = $line.find('[data-line-gross]');
  const gross    = pr.number($gross.val());
  const contained = $line.find('[data-equipment-only] input[value="in"]').is(':checked');
  const words    = [];

  const known = pr.known[ref];
  if (battery && known && !isNaN(energy) && Math.abs(energy - known) > 0.05) {
    words.push(String($form.data('text-energy')).replace('%s', format(known) + ' ' + ($line.find('[data-energy-unit]').text() || 'Wh')));
  }
  if (battery && !contained && perPack > 0 && !isNaN(net) && net / perPack > Number($form.data('max-article'))) {
    words.push(String($form.data('text-heavy')).replace('%s', format(net / perPack)));
  }
  let invalid = '';
  if (!isNaN(gross) && !isNaN(net)) {
    if (gross < net) {
      invalid = String($form.data('text-gross-less'));
      // Under the field already when the server refused it
      if (!$gross.closest('.dolitmd-request__field').find('.dolitmd-request__error').length) {
        words.push(invalid);
      }
    } else if (Math.abs(gross - net) < 0.0005) {
      words.push(String($form.data('text-gross-equal')));
    }
  }
  if ($gross.length) {
    $gross.get(0).setCustomValidity(invalid);
    $gross.closest('.dolitmd-request__field').toggleClass('is-invalid', invalid !== '');
  }

  const $warns = $line.find('[data-line-warns]').empty();
  words.forEach(function(word) {
    $warns.append($('<li>').text(word));
  });
  $warns.prop('hidden', words.length === 0);

  window.dolitmd.publicrequest.showSp188($form, $line, {un: un, energy: energy, gross: !isNaN(gross) ? gross : net});
};

/**
 * Whether the special provision 188 (small lithium batteries) applies to a line, and why not: its energy within the
 * limit of its kind (cell or button cell, battery), no special case, a package of 30 kg gross at most for batteries
 * alone. Told to the customer, checked by the team on the safety data sheet
 *
 * @param   {jQuery} $form Form
 * @param   {jQuery} $line Line
 * @param   {Object} line  un, energy, gross weight of a package
 * @returns {void}
 */
window.dolitmd.publicrequest.showSp188 = function($form, $line, line) {
  const sp    = $form.data('sp188') || {};
  const type  = window.dolitmd.publicrequest.batteries[line.un];
  const $info = $line.find('[data-sp188]');
  if (!type || isNaN(line.energy) || !sp.limits) {
    $info.prop('hidden', true).text('');
    return;
  }
  const kind   = String($line.find('[name$="[kind]"]').val() || 'Battery');
  const limit  = sp.limits[type][kind === 'Battery' ? 'battery' : 'cell'];
  const unit   = type === 'metal' ? ' g' : ' Wh';
  let text     = sp.yes;
  let applies  = true;
  if ($line.find('[name$="[special][]"]:checked').length) {
    text    = sp.special;
    applies = false;
  } else if (line.energy > limit) {
    text    = String(sp.energy).replace('%s', String(limit) + unit);
    applies = false;
  } else if (sp.package_un.indexOf(line.un) !== -1 && !isNaN(line.gross) && line.gross > sp.package_kg) {
    text    = sp.weight;
    applies = false;
  }
  $info.prop('hidden', false).toggleClass('is-applicable', applies).text(text);
};

/**
 * Outside Europe, the word and the choice between the air and the sea
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.syncParties = function($form) {
  const europe  = ($form.data('europe') || []).map(String);
  const country = String($form.find('[data-destination]').val() || '');
  const outside = country !== '' && country !== '0' && europe.indexOf(country) === -1;
  window.dolitmd.publicrequest.toggle($form.find('[data-outside-europe]'), outside);
};

/**
 * Pallets: their number, and when there are several the packages of each line on each pallet, the weight of each.
 * The values typed are kept when the table is drawn again
 *
 * @param   {jQuery}  $form Form
 * @param   {Boolean} first First drawing: the values sent before
 * @returns {void}
 */
window.dolitmd.publicrequest.syncPallets = function($form, first) {
  const pr     = window.dolitmd.publicrequest;
  const $block = $form.find('[data-pallets-block]');
  const on     = $form.find('[data-palletized]').is(':checked');
  pr.toggle($block, on);
  const $table = $block.find('[data-split-table]');
  const count  = Math.min(30, parseInt($block.find('[data-pallets-count]').val(), 10) || 0);
  if (!on || count < 1) {
    $table.empty();
    $block.find('[data-split-help], [data-split-warn]').prop('hidden', true);
    return;
  }

  // Values in place, else the ones sent before
  const split   = first ? ($block.data('split') || {}) : {};
  const weights = first ? ($block.data('weights') || {}) : {};
  $table.find('[data-split-cell]').each(function() {
    split[this.dataset.key] = split[this.dataset.key] || {};
    split[this.dataset.key][this.dataset.pallet] = this.value;
  });
  $table.find('[data-weight-cell]').each(function() {
    weights[this.dataset.pallet] = this.value;
  });

  const $lines = $form.find('[data-goods-list] [data-goods-line]');
  const esc    = function(text) {
    return $('<span>').text(String(text)).html();
  };
  let html = '<table><thead><tr><th>' + esc($table.data('label-product')) + '</th>';
  for (let p = 1; p <= count; p++) {
    html += '<th>' + esc(String($table.data('label-pallet')).replace('%s', p)) + '</th>';
  }
  html += '</tr></thead><tbody>';
  if (count > 1) {
    $lines.each(function(i) {
      const key = this.dataset.key;
      const ref = $(this).find('[data-line-ref]').val() || '#' + (i + 1);
      html += '<tr><td>' + esc(ref) + ' <span class="dolitmd-request__help">(' + esc($(this).find('[data-line-packages]').val() || 0) + ')</span></td>';
      for (let p = 1; p <= count; p++) {
        const value = split[key] && split[key][p] !== undefined ? split[key][p] : '';
        html += '<td><input type="number" min="0" step="1" name="split[' + esc(key) + '][' + p + ']" value="' + esc(value) + '" data-split-cell data-key="' + esc(key) + '" data-pallet="' + p + '"></td>';
      }
      html += '</tr>';
    });
  }
  html += '<tr class="dolitmd-request__split-weight"><td>' + esc($table.data('label-weight')) + '</td>';
  for (let p = 1; p <= count; p++) {
    html += '<td><input type="text" inputmode="decimal" name="weights[' + p + ']" value="' + esc(weights[p] || '') + '" placeholder="kg" data-weight-cell data-pallet="' + p + '"></td>';
  }
  html += '</tr></tbody></table>';
  $table.html(html);
  $block.find('[data-split-help]').prop('hidden', count < 2);
  pr.checkSplit($form);
};

/**
 * Packages of a line not all on the pallets, or a pallet left empty: a word, the team checks it with the customer
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.checkSplit = function($form) {
  const $warn  = $form.find('[data-split-warn]');
  const $cells = $form.find('[data-split-cell]');
  if (!$cells.length) {
    $warn.prop('hidden', true);
    return;
  }
  const refs   = [];
  const filled = {};
  $form.find('[data-goods-list] [data-goods-line]').each(function(i) {
    const key      = this.dataset.key;
    const packages = parseInt($(this).find('[data-line-packages]').val(), 10) || 0;
    let placed     = 0;
    $cells.filter('[data-key="' + key + '"]').each(function() {
      const n = parseInt(this.value, 10) || 0;
      placed += n;
      filled[this.dataset.pallet] = (filled[this.dataset.pallet] || 0) + n;
    });
    if (placed !== packages) {
      refs.push($(this).find('[data-line-ref]').val() || '#' + (i + 1));
    }
  });
  const empty = Object.keys(filled).filter(function(p) {
    return filled[p] === 0;
  });
  const show = refs.length > 0 || empty.length > 0;
  $warn.prop('hidden', !show).text(show ? String($warn.data('text')) : '');
};

/**
 * A text of the page with its values: each %s in turn
 *
 * @param   {String} text   Text
 * @param   {Array}  values Values
 * @returns {String}
 */
window.dolitmd.publicrequest.format = function(text, values) {
  let i = 0;
  return String(text).replace(/%s/g, function() {
    const value = values[i++];
    return value === undefined ? '' : String(value);
  });
};

/**
 * A size in megabytes, one decimal: « 7,8 »
 *
 * @param   {Number} bytes Size
 * @returns {String}
 */
window.dolitmd.publicrequest.megabytes = function(bytes) {
  return String(Math.round(bytes / 104857.6) / 10).replace('.', ',');
};

/**
 * Files over the sizes the server takes: a file too big, or all the files together beyond what a sending takes (beyond,
 * PHP drops the whole form, fields included). Told under the field, the form not sent
 *
 * @param   {jQuery}  $form Form
 * @returns {Boolean}       Files taken
 */
window.dolitmd.publicrequest.checkFiles = function($form) {
  const pr       = window.dolitmd.publicrequest;
  const maxFile  = Number($form.data('max-file')) || 0;
  const maxTotal = Number($form.data('max-total')) || 0;
  const $inputs  = $form.find('input[type="file"]');
  const messages = [];
  let total      = 0;
  let last       = -1;
  $inputs.each(function(i) {
    messages[i] = '';
    Array.prototype.forEach.call(this.files || [], function(file) {
      total += file.size;
      if (messages[i] === '' && maxFile > 0 && file.size > maxFile) {
        messages[i] = pr.format($form.data('text-file-big'), [file.name, pr.megabytes(maxFile)]);
      }
    });
    if (this.files && this.files.length && messages[i] === '') {
      last = i;
    }
  });
  // All together: under the last field with files (the pictures, the heaviest ones)
  if (maxTotal > 0 && total > maxTotal && last >= 0) {
    messages[last] = pr.format($form.data('text-files-big'), [pr.megabytes(total), pr.megabytes(maxTotal)]);
  }
  $inputs.each(function(i) {
    pr.fileError($(this), messages[i]);
  });
  return messages.every(function(message) {
    return message === '';
  });
};

/**
 * The word of a file field, empty: none. The browser refuses to send the form while there is one
 *
 * @param   {jQuery} $input  File field
 * @param   {String} message Word
 * @returns {void}
 */
window.dolitmd.publicrequest.fileError = function($input, message) {
  const $field = $input.closest('.dolitmd-request__field');
  $field.find('[data-file-error]').remove();
  $input.get(0).setCustomValidity(message);
  if (message !== '') {
    $field.append($('<span class="dolitmd-request__error" role="alert" data-file-error>').text(message));
  }
  // The error of the server under it stays until the form is sent again
  $field.toggleClass('is-invalid', message !== '' || $field.find('.dolitmd-request__error').length > 0);
};

/**
 * The requester and the addresses typed, kept for the next request
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.remember = function($form) {
  const pr        = window.dolitmd.publicrequest;
  const requester = {};
  $form.find('[data-remember]').each(function() {
    requester[this.name] = this.value;
  });
  const book = pr.read(pr.storage.book, []);
  $form.find('[data-party]').not('[hidden]').each(function() {
    const address = pr.address($(this));
    if (!address.name || !address.zip) {
      return;
    }
    const id = (address.name + '|' + address.zip).toUpperCase();
    for (let i = book.length - 1; i >= 0; i--) {
      if ((String(book[i].name) + '|' + String(book[i].zip)).toUpperCase() === id) {
        book.splice(i, 1);
      }
    }
    book.unshift(address);
  });
  try {
    window.localStorage.setItem(pr.storage.requester, JSON.stringify(requester));
    window.localStorage.setItem(pr.storage.book, JSON.stringify(book.slice(0, pr.bookSize)));
  } catch (error) {
    // Storage off (private browsing): typed again next time
  }
};

/**
 * An address of the form, field by field
 *
 * @param   {jQuery} $party Block of the address
 * @returns {Object}
 */
window.dolitmd.publicrequest.address = function($party) {
  const address = {};
  $party.find('[data-party-field]').each(function() {
    address[this.dataset.partyField] = this.value;
  });
  return address;
};

/**
 * A value kept by the browser
 *
 * @param   {String} key      Key
 * @param   {*}      fallback Value when none
 * @returns {*}
 */
window.dolitmd.publicrequest.read = function(key, fallback) {
  try {
    const value = JSON.parse(window.localStorage.getItem(key) || 'null');
    return value !== null && typeof value === typeof fallback ? value : fallback;
  } catch (error) {
    return fallback;
  }
};

/**
 * The requester of the last request, in the fields still empty
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.restore = function($form) {
  const data = window.dolitmd.publicrequest.read(window.dolitmd.publicrequest.storage.requester, {});
  $form.find('[data-remember]').each(function() {
    if (this.value === '' && typeof data[this.name] === 'string') {
      this.value = data[this.name];
    }
  });
};

/**
 * The addresses already used in this browser, offered above each address (none: the list stays hidden)
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.fillBooks = function($form) {
  const book = window.dolitmd.publicrequest.read(window.dolitmd.publicrequest.storage.book, []);
  if (!Array.isArray(book) || !book.length) {
    return;
  }
  $form.find('[data-address-book]').each(function() {
    const $select = $(this);
    book.forEach(function(address, i) {
      $select.append($('<option>').val(i).text([address.name, address.zip, address.town].filter(Boolean).join(' - ')));
    });
    $select.prop('hidden', false).data('book', book);
  });
};

/**
 * An address of the list in the fields
 *
 * @param   {jQuery} $select List
 * @returns {void}
 */
window.dolitmd.publicrequest.useAddress = function($select) {
  const address = ($select.data('book') || [])[parseInt($select.val(), 10)];
  if (!address) {
    return;
  }
  const $party = $select.closest('[data-party]');
  $party.find('[data-party-field]').each(function() {
    if (typeof address[this.dataset.partyField] === 'string') {
      $(this).val(address[this.dataset.partyField]).trigger('change');
    }
  });
  $select.val('');
};
