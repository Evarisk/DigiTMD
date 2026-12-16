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
 * \brief   Public form of a DGD request (public/tmd/request.php): lines of goods added and removed, the word about the
 *          subcontracting by air or by sea, the requester remembered by the browser for the next request, sent once
 */

'use strict';

/**
 * Init publicrequest JS
 *
 * @type {Object}
 */
window.dolitmd.publicrequest = {};

/**
 * Key of the requester kept in the browser
 *
 * @type {String}
 */
window.dolitmd.publicrequest.storageKey = 'dolitmd-public-request-requester';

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
  window.dolitmd.publicrequest.event($form);
  window.dolitmd.publicrequest.restore($form);
  window.dolitmd.publicrequest.renumber($form);
};

/**
 * Events of the form
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.event = function($form) {
  $form.on('click', '[data-goods-add]', function() {
    window.dolitmd.publicrequest.addLine($form);
  });
  $form.on('click', '[data-goods-remove]', function() {
    $(this).closest('[data-goods-line]').remove();
    window.dolitmd.publicrequest.renumber($form);
  });
  $form.on('change', '[data-transport]', function() {
    $form.find('[data-transport-info]').prop('hidden', $form.find('[data-transport]:checked').val() === 'road');
  });
  $form.on('submit', function() {
    window.dolitmd.publicrequest.remember($form);
    // Sent once: the files may take a while
    $form.find('[data-request-submit]').prop('disabled', true).addClass('is-sending');
  });
};

/**
 * A new line of goods, from the model of the page, its fields named by its place
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.addLine = function($form) {
  const $list = $form.find('[data-goods-list]');
  const max   = parseInt($list.data('goods-max'), 10) || 20;
  if ($list.children('[data-goods-line]').length >= max) {
    return;
  }
  const html  = $form.find('[data-goods-template]').html();
  const index = Date.now();
  const $line = $(html.replace(/__index__/g, index));
  $list.append($line);
  window.dolitmd.publicrequest.renumber($form);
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
 * The requester (name, company, mail, phone) kept for the next request
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.remember = function($form) {
  const data = {};
  $form.find('[data-remember]').each(function() {
    data[this.name] = this.value;
  });
  try {
    window.localStorage.setItem(window.dolitmd.publicrequest.storageKey, JSON.stringify(data));
  } catch (error) {
    // Storage off (private browsing): typed again next time
  }
};

/**
 * The requester of the last request, in the fields still empty
 *
 * @param   {jQuery} $form Form
 * @returns {void}
 */
window.dolitmd.publicrequest.restore = function($form) {
  let data = null;
  try {
    data = JSON.parse(window.localStorage.getItem(window.dolitmd.publicrequest.storageKey) || 'null');
  } catch (error) {
    data = null;
  }
  if (!data || typeof data !== 'object') {
    return;
  }
  $form.find('[data-remember]').each(function() {
    if (this.value === '' && typeof data[this.name] === 'string') {
      this.value = data[this.name];
    }
  });
};
