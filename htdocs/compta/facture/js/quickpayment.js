/* Copyright (C) 2026		iouston informatique		<contact@iouston.com>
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
 *
 * Quick payment dialog of the customer invoice list (one payment on one or several invoices of the same customer).
 * Configuration is provided by htdocs/compta/facture/tpl/quickpayment_dialog.tpl.php into window.quickPaymentConf.
 */
(function ($) {
	'use strict';

	if (typeof $ === 'undefined' || typeof window.quickPaymentConf === 'undefined') {
		return;
	}

	var conf = window.quickPaymentConf;
	var $dialog = null;
	var $form = null;
	var saving = false;

	function escapeHtml(text) {
		return $('<span>').text(text === null || text === undefined ? '' : String(text)).html();
	}

	function showError(message) {
		var $err = $('#quickpayment-error');
		if (message) {
			$err.html(message).removeClass('hideobject');
		} else {
			$err.empty().addClass('hideobject');
		}
	}

	function ajaxErrorMessage(xhr) {
		if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
			return xhr.responseJSON.message;
		}
		return escapeHtml(conf.i18n.error + (xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : ''));
	}

	function field(name) {
		return $form.find('[name="' + name + '"]');
	}

	function setSelect(name, value) {
		var $sel = field(name);
		if (!$sel.length) {
			return;
		}
		if (value && $sel.find('option[value="' + value + '"]').length) {
			$sel.val(String(value));
		} else {
			$sel.val($sel.find('option:first').val());
		}
		$sel.trigger('change');
	}

	/* Convert a user input ("1 234,56", "1234.56", "1.234,56") into a number */
	function parseAmount(value) {
		var s = String(value === null || value === undefined ? '' : value).replace(/[\s  ']/g, '');
		if (s === '') {
			return 0;
		}
		if (s.indexOf(',') !== -1 && s.indexOf('.') !== -1) {
			if (s.lastIndexOf(',') > s.lastIndexOf('.')) {
				s = s.replace(/\./g, '').replace(',', '.');
			} else {
				s = s.replace(/,/g, '');
			}
		} else {
			s = s.replace(',', '.');
		}
		var n = parseFloat(s);
		return isNaN(n) ? 0 : n;
	}

	function formatAmount(n) {
		var decimals = parseInt(conf.decimals, 10);
		if (isNaN(decimals) || decimals < 0) {
			decimals = 2;
		}
		var parts = Math.abs(n).toFixed(decimals).split('.');
		var intpart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, conf.thousandSep || '');
		return (n < 0 ? '-' : '') + intpart + (parts.length > 1 ? (conf.decimalSep || '.') + parts[1] : '');
	}

	function amountInput($row) {
		return $row.find('input.quickpayment-amount');
	}

	function updateTotal() {
		var total = 0;
		var nbchecked = 0;
		var $rows = $('#quickpayment-invoices tr');
		$rows.each(function () {
			var $row = $(this);
			if ($row.find('input.quickpayment-check').is(':checked')) {
				nbchecked++;
				total += parseAmount(amountInput($row).val());
			}
		});
		$('#quickpayment-total').text(formatAmount(total));
		$('#quickpayment-checkall').prop('checked', $rows.length > 0 && nbchecked === $rows.length);
	}

	function setLineChecked($row, checked) {
		var $amount = amountInput($row);
		$row.find('input.quickpayment-check').prop('checked', checked);
		if (checked) {
			if (parseAmount($amount.val()) <= 0) {
				$amount.val($row.data('remain'));
			}
		} else {
			$amount.val('');
		}
	}

	function renderInvoices(invoices) {
		var $body = $('#quickpayment-invoices').empty();
		$.each(invoices || [], function (i, inv) {
			var $tr = $('<tr class="oddeven"></tr>').data('remain', inv.remaintopay);
			$tr.append('<td class="center"><input type="checkbox" class="quickpayment-check"></td>');
			var ref = '<a href="' + conf.invoiceUrl + encodeURIComponent(inv.id) + '" target="_blank" rel="noopener">' + escapeHtml(inv.ref) + '</a>';
			if (inv.ref_client) {
				ref += '<div class="opacitymedium small tdoverflowmax200" title="' + escapeHtml(inv.ref_client) + '">' + escapeHtml(inv.ref_client) + '</div>';
			}
			$tr.append('<td class="nowraponall">' + ref + '</td>');
			$tr.append('<td class="center nowraponall">' + escapeHtml(inv.date) + '</td>');
			$tr.append('<td class="center nowraponall">' + escapeHtml(inv.date_lim) + (inv.late ? ' ' + conf.pictoLate : '') + '</td>');
			$tr.append('<td class="right nowraponall">' + escapeHtml(inv.total_ttc) + '</td>');
			$tr.append('<td class="right nowraponall">' + escapeHtml(inv.remaintopay_label) + '</td>');
			var $input = $('<input type="text" class="quickpayment-amount right width75" autocomplete="off">')
				.attr('name', 'amounts[' + parseInt(inv.id, 10) + ']');
			$tr.append($('<td class="right nowraponall"></td>').append($input));
			$body.append($tr);
			setLineChecked($tr, !!inv.selected);
		});
		updateTotal();
	}

	function resetForm() {
		$form.find('input[type="text"], input[type="date"], textarea').val('');
		$form.find('select').each(function () {
			$(this).val($(this).find('option:first').val()).trigger('change');
		});
		showError('');
		$('#quickpayment-header, #quickpayment-invoices, #quickpayment-total-remain').empty();
		$('#quickpayment-total').text('');
		$('#quickpayment-truncated').addClass('hideobject');
	}

	function setSaving(state) {
		saving = state;
		$dialog.parent().find('.quickpayment-save').prop('disabled', state);
	}

	function updateListRow(inv) {
		var $link = $('a.quickpayment-open[data-id="' + parseInt(inv.id, 10) + '"]');
		if (!$link.length) {
			return;
		}
		if (inv.paid) {
			if (inv.status_html) {
				$link.closest('tr').find('.badge-status').first().closest('td').html(inv.status_html);
			}
			$link.closest('td').html(conf.pictoPaid);
		} else {
			$link.attr('title', conf.i18n.remainToPay + ': ' + inv.remaintopay_label);
		}
	}

	function save() {
		if (saving) {
			return;
		}
		showError('');
		setSaving(true);

		var payload = $form.find(':input').not('input.quickpayment-check, #quickpayment-checkall').filter(function () {
			if ($(this).hasClass('quickpayment-amount')) {
				return $(this).closest('tr').find('input.quickpayment-check').is(':checked');
			}
			return true;
		}).serializeArray();
		payload.push({name: 'action', value: 'save'});
		payload.push({name: 'facid', value: $form.data('facid')});
		payload.push({name: 'token', value: conf.token});

		$.ajax({url: conf.ajaxUrl, method: 'POST', dataType: 'json', data: $.param(payload)}).done(function (data) {
			if (!data || !data.success) {
				setSaving(false);
				showError(data && data.message ? data.message : escapeHtml(conf.i18n.error));
				return;
			}
			var msg = escapeHtml(data.message);
			if (data.payment_url) {
				msg += ' <a href="' + data.payment_url + '">' + escapeHtml(data.payment_ref) + '</a>';
			}
			$.jnotify(msg, 'ok');
			$.each(data.warnings || [], function (i, w) {
				$.jnotify(escapeHtml(w), 'warning', true);
			});
			$.each(data.invoices || [], function (i, inv) {
				updateListRow(inv);
			});
			$dialog.dialog('close');
		}).fail(function (xhr) {
			setSaving(false);
			showError(ajaxErrorMessage(xhr));
		});
	}

	function open(link) {
		var facid = $(link).data('id');

		resetForm();
		$form.data('facid', facid);
		$dialog.dialog('option', 'title', conf.i18n.title + ' - ' + $(link).data('ref'));
		$dialog.dialog('open');
		setSaving(true);

		$.ajax({url: conf.ajaxUrl, method: 'GET', dataType: 'json', data: {action: 'info', facid: facid, token: conf.token}}).done(function (data) {
			if (!data || !data.success) {
				showError(data && data.message ? data.message : escapeHtml(conf.i18n.error));
				return;
			}
			setSaving(false);
			var header = '<strong>' + escapeHtml(data.ref) + '</strong>';
			if (data.thirdparty) {
				header += ' - ' + escapeHtml(data.thirdparty);
			}
			header += ' <span class="opacitymedium">(' + escapeHtml(data.total_ttc) + ')</span>';
			$('#quickpayment-header').html(header);

			renderInvoices(data.invoices);
			if (data.invoices && data.invoices.length > 1) {
				$('#quickpayment-total-remain').text('(' + conf.i18n.totalRemain + ': ' + data.total_remain_label + ')');
			}
			$('#quickpayment-truncated').toggleClass('hideobject', !data.truncated);
			field('datepaye').val(data.date);
			field('chqemetteur').val(data.chqemetteur);
			setSelect('paiementcode', data.paymentmode);
			if (conf.bankEnabled) {
				setSelect('accountid', data.accountid);
			}
			amountInput($('#quickpayment-invoices tr').first()).trigger('focus').select();
		}).fail(function (xhr) {
			showError(ajaxErrorMessage(xhr));
		});
	}

	$(function () {
		$dialog = $('#quickpayment-dialog');
		$form = $('#quickpayment-form');
		if (!$dialog.length || typeof $.fn.dialog !== 'function') {
			return;
		}

		$dialog.removeClass('hideobject').dialog({
			autoOpen: false,
			modal: true,
			width: Math.max(320, Math.min(1150, $(window).width() - 40)),
			buttons: [
				{text: conf.i18n.save, 'class': 'button quickpayment-save', click: save},
				{text: conf.i18n.cancel, 'class': 'button button-cancel', click: function () {
					$dialog.dialog('close');
				}}
			],
			open: function () {
				// select2 into a jQuery UI dialog: attach the dropdown to the dialog
				if ($.fn.select2) {
					$form.find('select').each(function () {
						var $s = $(this);
						if ($s.hasClass('select2-hidden-accessible')) {
							$s.select2('destroy');
						}
						$s.select2({dropdownParent: $dialog, width: '280px', minimumResultsForSearch: 10});
					});
				}
			}
		});

		$form.on('change', 'input.quickpayment-check', function () {
			var $row = $(this).closest('tr');
			setLineChecked($row, $(this).is(':checked'));
			updateTotal();
		});
		$form.on('input', 'input.quickpayment-amount', function () {
			$(this).closest('tr').find('input.quickpayment-check').prop('checked', parseAmount($(this).val()) !== 0);
			updateTotal();
		});
		$('#quickpayment-checkall').on('change', function () {
			var checked = $(this).is(':checked');
			$('#quickpayment-invoices tr').each(function () {
				setLineChecked($(this), checked);
			});
			updateTotal();
		});
		$('#quickpayment-payall').on('click', function (e) {
			e.preventDefault();
			$('#quickpayment-invoices tr').each(function () {
				amountInput($(this)).val('');
				setLineChecked($(this), true);
			});
			updateTotal();
		});
		$form.on('keydown', 'input', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				save();
			}
		});
		$(document).on('click', 'a.quickpayment-open', function (e) {
			e.preventDefault();
			open(this);
		});
	});
})(window.jQuery);
