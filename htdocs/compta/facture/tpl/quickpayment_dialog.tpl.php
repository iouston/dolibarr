<?php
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
 */

/**
 *	\file       htdocs/compta/facture/tpl/quickpayment_dialog.tpl.php
 *	\ingroup    facture
 *	\brief      Dialog to enter a customer payment from the customer invoice list (column "Quick payment")
 *
 *	Need $conf, $langs, $form
 */

// Protection to avoid direct call of template
if (empty($conf) || !is_object($conf)) {
	print "Error, template page can't be called as URL";
	exit(1);
}

/**
 * @var Conf $conf
 * @var Form $form
 * @var Translate $langs
 */

$langs->loadLangs(array('bills', 'banks', 'companies'));

print '<div id="quickpayment-dialog" class="hideobject" title="'.dolPrintHTMLForAttribute($langs->transnoentities('DoPayment')).'">';
print '<div id="quickpayment-form">';
print '<div id="quickpayment-header" class="marginbottomonly"></div>';
print '<div id="quickpayment-error" class="error marginbottomonly hideobject"></div>';

// Unpaid invoices of the customer: one amount per invoice for one payment
print '<div class="bold marginbottomonly">'.$langs->trans('QuickPaymentInvoicesToPay').'</div>';
print '<div class="div-table-responsive-no-min" style="max-height: 380px; overflow-y: auto;">';
print '<table class="noborder centpercent">';
print '<thead><tr class="liste_titre">';
print '<th class="center width20"><input type="checkbox" id="quickpayment-checkall" title="'.dolPrintHTMLForAttribute($langs->transnoentities('QuickPaymentPayAll')).'"></th>';
print '<th>'.$langs->trans('Ref').'</th>';
print '<th class="center">'.$langs->trans('Date').'</th>';
print '<th class="center">'.$langs->trans('DateDue').'</th>';
print '<th class="right">'.$langs->trans('AmountTTC').'</th>';
print '<th class="right">'.$langs->trans('RemainderToPay').'</th>';
print '<th class="right fieldrequired">'.$langs->trans('PaymentAmount').'</th>';
print '</tr></thead>';
print '<tbody id="quickpayment-invoices"></tbody>';
print '<tfoot><tr class="liste_total">';
print '<td colspan="5" class="right">';
print '<a href="#" id="quickpayment-payall">'.$langs->trans('QuickPaymentPayAll').'</a>';
print ' <span class="opacitymedium small" id="quickpayment-total-remain"></span></td>';
print '<td class="right">'.$langs->trans('QuickPaymentTotal').'</td>';
print '<td class="right nowraponall"><strong id="quickpayment-total"></strong> '.$langs->getCurrencySymbol($conf->currency).'</td>';
print '</tr></tfoot>';
print '</table>';
print '</div>';
print '<div class="opacitymedium small hideobject" id="quickpayment-truncated">'.$langs->trans('QuickPaymentTruncated').'</div>';

print '<br>';
print '<table class="border centpercent">';
// Payment mode
print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans('PaymentMode').'</td><td>';
print $form->select_types_paiements('', 'paiementcode', 'CRDT', 2, 1, 0, 0, 1, 'maxwidth300', 1);
print '</td></tr>';
// Date
print '<tr><td class="fieldrequired">'.$langs->trans('Date').'</td><td>';
print '<input type="date" name="datepaye" value="">';
print '</td></tr>';
// Bank account
if (isModEnabled('bank')) {
	print '<tr><td class="fieldrequired">'.$langs->trans('AccountToCredit').'</td><td>';
	print img_picto('', 'bank_account', 'class="pictofixedwidth"');
	print $form->select_comptes('', 'accountid', 0, '', 2, '', 0, 'maxwidth300', 1);
	print '</td></tr>';
}
// Optional details
print '<tr><td>'.$langs->trans('Numero').' <span class="opacitymedium small">('.$langs->trans('ChequeOrTransferNumber').')</span></td>';
print '<td><input type="text" name="num_paiement" class="maxwidth200" value=""></td></tr>';
print '<tr><td>'.$langs->trans('CheckTransmitter').' <span class="opacitymedium small">('.$langs->trans('ChequeMaker').')</span></td>';
print '<td><input type="text" name="chqemetteur" class="maxwidth300" value=""></td></tr>';
print '<tr><td>'.$langs->trans('Bank').' <span class="opacitymedium small">('.$langs->trans('ChequeBank').')</span></td>';
print '<td><input type="text" name="chqbank" class="maxwidth300" value=""></td></tr>';
print '<tr><td class="tdtop">'.$langs->trans('Comments').'</td>';
print '<td><textarea name="comment" class="quatrevingtpercent" rows="2"></textarea></td></tr>';
print '</table>';

print '</div>';
print '</div>';

// Number separators, same conventions as price()
$quickpaymentdec = $langs->transnoentitiesnoconv('SeparatorDecimal');
$quickpaymentthousand = $langs->transnoentitiesnoconv('SeparatorThousand');
if ($quickpaymentthousand == 'None') {
	$quickpaymentthousand = '';
} elseif ($quickpaymentthousand == 'Space') {
	$quickpaymentthousand = ' ';
}
$quickpaymentconf = array(
	'ajaxUrl' => DOL_URL_ROOT.'/compta/facture/ajax/quickpayment.php',
	'invoiceUrl' => DOL_URL_ROOT.'/compta/facture/card.php?facid=',
	'decimalSep' => $quickpaymentdec,
	'thousandSep' => $quickpaymentthousand,
	'decimals' => getDolGlobalInt('MAIN_MAX_DECIMALS_TOT', 2),
	'token' => currentToken(),
	'bankEnabled' => isModEnabled('bank') ? 1 : 0,
	'pictoPaid' => img_picto($langs->transnoentities('BillStatusPaid'), 'tick'),
	'pictoLate' => img_warning($langs->transnoentities('Late')),
	'i18n' => array(
		'title' => $langs->transnoentities('DoPayment'),
		'save' => $langs->transnoentities('Save'),
		'cancel' => $langs->transnoentities('Cancel'),
		'remainToPay' => $langs->transnoentities('RemainderToPay'),
		'totalRemain' => $langs->transnoentities('QuickPaymentTotalRemain'),
		'error' => $langs->transnoentities('Error'),
	),
);
print '<script>var quickPaymentConf = '.json_encode($quickpaymentconf).';</script>'."\n";
print '<script src="'.DOL_URL_ROOT.'/compta/facture/js/quickpayment.js"></script>'."\n";
