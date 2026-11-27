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
 *	\file       htdocs/compta/facture/ajax/quickpayment.php
 *	\ingroup    facture
 *	\brief      Ajax endpoint of the quick payment dialog of the customer invoice list.
 *				action=info: unpaid invoices of the customer, action=save: record one payment on one or several invoices.
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

// Load Dolibarr environment
require '../../../main.inc.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('bills', 'banks', 'errors'));

$action = GETPOST('action', 'aZ09');
$facid = GETPOSTINT('facid');

// Max number of unpaid invoices of the customer proposed into the dialog
$maxinvoices = 100;


/**
 * Return a JSON answer and end the script
 *
 * @param	array<string,mixed>	$data		Data to return
 * @param	int					$httpcode	HTTP code
 * @return	void
 */
function quickPaymentJsonExit($data, $httpcode = 200)
{
	global $db;

	http_response_code($httpcode);
	print json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
	$db->close();
	exit(0);
}

/**
 * Check that an invoice can receive a quick payment
 *
 * @param	Facture		$invoice	Invoice
 * @return	string					Error message, empty string if OK
 */
function quickPaymentCheckInvoice($invoice)
{
	global $conf, $langs;

	if ((int) $invoice->status != Facture::STATUS_VALIDATED || !empty($invoice->paye) || $invoice->type == Facture::TYPE_CREDIT_NOTE) {
		return $langs->transnoentities('QuickPaymentInvoiceNotUnpaid', $invoice->ref);
	}
	$invoicecurrency = empty($invoice->multicurrency_code) ? $conf->currency : $invoice->multicurrency_code;
	if (isModEnabled('multicurrency') && $invoicecurrency != $conf->currency) {
		return $langs->transnoentities('QuickPaymentOtherCurrency', $invoicecurrency);
	}
	return '';
}


/*
 * Actions
 */

top_httphead('application/json');

if (!isModEnabled('invoice') || !$user->hasRight('facture', 'paiement')) {
	quickPaymentJsonExit(array('success' => false, 'message' => $langs->transnoentities('NotEnoughPermissions')), 403);
}
if ($facid <= 0) {
	quickPaymentJsonExit(array('success' => false, 'message' => $langs->transnoentities('ErrorBadParameters')), 400);
}

$invoice = new Facture($db);
if ($invoice->fetch($facid) <= 0) {
	quickPaymentJsonExit(array('success' => false, 'message' => $langs->transnoentities('ErrorRecordNotFound')), 404);
}

// Same restrictions as the invoice card (external users, sales representatives limited to their customers...)
if (!restrictedArea($user, 'facture', $invoice->id, '', '', 'fk_soc', 'rowid', 0, 1)) {
	quickPaymentJsonExit(array('success' => false, 'message' => $langs->transnoentities('NotEnoughPermissions')), 403);
}

$checkerror = quickPaymentCheckInvoice($invoice);
if ($checkerror) {
	quickPaymentJsonExit(array('success' => false, 'message' => dol_escape_htmltag($checkerror)));
}

if ($action == 'info') {
	$remaintopay = (float) price2num($invoice->getRemainToPay(0), 'MT');
	if ($remaintopay <= 0) {
		quickPaymentJsonExit(array('success' => false, 'message' => dol_escape_htmltag($langs->transnoentities('QuickPaymentNothingToPay', $invoice->ref))));
	}
	$invoice->fetch_thirdparty();

	$invoices = array();
	$invoices[] = array(
		'id' => (int) $invoice->id,
		'ref' => $invoice->ref,
		'ref_client' => (string) $invoice->ref_customer,
		'date' => dol_print_date($invoice->date, 'day'),
		'date_lim' => dol_print_date($invoice->date_lim_reglement, 'day'),
		'late' => (!empty($invoice->date_lim_reglement) && $invoice->date_lim_reglement < dol_now()) ? 1 : 0,
		'total_ttc' => price($invoice->total_ttc, 0, $langs, 0, -1, 'MT', $conf->currency),
		'remaintopay' => price($remaintopay, 0, $langs, 0, -1, 'MT'),
		'remaintopay_label' => price($remaintopay, 0, $langs, 0, -1, 'MT', $conf->currency),
		'selected' => 1,
	);
	$totalremain = $remaintopay;

	// Other unpaid invoices of the customer: a customer often pays several invoices with one payment
	$sql = "SELECT f.rowid, f.ref, f.ref_client, f.datef, f.date_lim_reglement, f.total_ttc,";
	$sql .= " (SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture as pf WHERE pf.fk_facture = f.rowid) as alreadypaid,";
	$sql .= " (SELECT SUM(rc.amount_ttc) FROM ".MAIN_DB_PREFIX."societe_remise_except as rc";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facture as fs ON fs.rowid = rc.fk_facture_source";
	$sql .= " WHERE rc.fk_facture = f.rowid";
	$sql .= " AND fs.type IN (".$db->sanitize(Facture::TYPE_STANDARD.",".Facture::TYPE_CREDIT_NOTE.",".Facture::TYPE_DEPOSIT.",".Facture::TYPE_SITUATION).")) as discountused";
	$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
	$sql .= " WHERE f.fk_soc = ".((int) $invoice->socid);
	$sql .= " AND f.entity IN (".getEntity('invoice').")";
	$sql .= " AND f.fk_statut = ".((int) Facture::STATUS_VALIDATED);
	$sql .= " AND f.paye = 0";
	$sql .= " AND f.type <> ".((int) Facture::TYPE_CREDIT_NOTE);
	$sql .= " AND f.rowid <> ".((int) $invoice->id);
	if (isModEnabled('multicurrency')) {
		$sql .= " AND (f.multicurrency_code IS NULL OR f.multicurrency_code = '' OR f.multicurrency_code = '".$db->escape($conf->currency)."')";
	}
	$sql .= " ORDER BY f.datef ASC, f.rowid ASC";
	$sql .= $db->plimit($maxinvoices + 1);

	$truncated = 0;
	$resql = $db->query($sql);
	if ($resql) {
		$nb = 0;
		while ($obj = $db->fetch_object($resql)) {
			$nb++;
			if ($nb > $maxinvoices) {
				$truncated = 1;
				break;
			}
			$remain = (float) price2num((float) $obj->total_ttc - (float) $obj->alreadypaid - (float) $obj->discountused, 'MT');
			if ($remain <= 0) {
				continue;
			}
			$datelim = $db->jdate($obj->date_lim_reglement);
			$totalremain += $remain;
			$invoices[] = array(
				'id' => (int) $obj->rowid,
				'ref' => $obj->ref,
				'ref_client' => (string) $obj->ref_client,
				'date' => dol_print_date($db->jdate($obj->datef), 'day'),
				'date_lim' => dol_print_date($datelim, 'day'),
				'late' => (!empty($datelim) && $datelim < dol_now()) ? 1 : 0,
				'total_ttc' => price($obj->total_ttc, 0, $langs, 0, -1, 'MT', $conf->currency),
				'remaintopay' => price($remain, 0, $langs, 0, -1, 'MT'),
				'remaintopay_label' => price($remain, 0, $langs, 0, -1, 'MT', $conf->currency),
				'selected' => 0,
			);
		}
		$db->free($resql);
	} else {
		dol_syslog('quickpayment: unpaid invoices query failed: '.$db->lasterror(), LOG_ERR);
	}

	quickPaymentJsonExit(array(
		'success' => true,
		'facid' => (int) $invoice->id,
		'ref' => $invoice->ref,
		'thirdparty' => is_object($invoice->thirdparty) ? $invoice->thirdparty->name : '',
		'total_ttc' => price($invoice->total_ttc, 0, $langs, 0, -1, 'MT', $conf->currency),
		'invoices' => $invoices,
		'total_remain_label' => price($totalremain, 0, $langs, 0, -1, 'MT', $conf->currency),
		'truncated' => $truncated,
		'paymentmode' => (string) $invoice->mode_reglement_code,
		'accountid' => (int) $invoice->fk_account,
		'date' => dol_print_date(dol_now(), '%Y-%m-%d', 'tzuserrel'),
		'chqemetteur' => is_object($invoice->thirdparty) ? $invoice->thirdparty->name : '',
	));
}

if ($action == 'save') {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || GETPOST('token', 'alpha') !== currentToken()) {
		quickPaymentJsonExit(array('success' => false, 'message' => $langs->transnoentities('ErrorBadParameters')), 403);
	}

	$errors = array();
	$warnings = array();

	$paiementcode = GETPOST('paiementcode', 'aZ09');
	$accountid = GETPOSTINT('accountid');
	$num_paiement = GETPOST('num_paiement', 'alphanohtml');
	$chqemetteur = GETPOST('chqemetteur', 'alphanohtml');
	$chqbank = GETPOST('chqbank', 'alphanohtml');
	$comment = GETPOST('comment', 'restricthtml');

	$datepaye = '';
	$rawdate = GETPOST('datepaye', 'alphanohtml');
	$reg = array();
	if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rawdate, $reg)) {
		$datepaye = dol_mktime(12, 0, 0, (int) $reg[2], (int) $reg[3], (int) $reg[1], 'tzuserrel');
	}

	// Amount per invoice: amounts[facid] = amount
	$rawamounts = GETPOST('amounts', 'array');
	if (!is_array($rawamounts)) {
		$rawamounts = array();
	}

	$amounts = array();
	$payinvoices = array();
	foreach ($rawamounts as $id => $rawamount) {
		$id = (int) $id;
		$amount = (float) price2num(trim((string) $rawamount), 'MT');
		if ($id <= 0 || $amount == 0) {
			continue;
		}
		if ($id == $invoice->id) {
			$inv = $invoice;
		} else {
			$inv = new Facture($db);
			if ($inv->fetch($id) <= 0) {
				$errors[] = $langs->transnoentities('ErrorRecordNotFound');
				continue;
			}
		}
		// All invoices of the payment must belong to the customer of the clicked invoice
		if ((int) $inv->socid != (int) $invoice->socid) {
			$errors[] = $langs->transnoentities('QuickPaymentOtherThirdparty', $inv->ref);
			continue;
		}
		$err = quickPaymentCheckInvoice($inv);
		if ($err) {
			$errors[] = $err;
			continue;
		}
		$remain = (float) price2num($inv->getRemainToPay(0), 'MT');
		if ($amount < 0) {
			$errors[] = $langs->transnoentities('QuickPaymentAmountNegative', $inv->ref);
			continue;
		}
		if ($amount > $remain) {
			$errors[] = $langs->transnoentities('QuickPaymentAmountTooHigh', $inv->ref, price($remain, 0, $langs, 0, -1, 'MT', $conf->currency));
			continue;
		}
		$amounts[$inv->id] = $amount;
		$payinvoices[$inv->id] = $inv;
	}

	if (empty($amounts) && empty($errors)) {
		$errors[] = $langs->transnoentities('QuickPaymentNoInvoiceSelected');
	}

	$paiementid = 0;
	if (empty($paiementcode)) {
		$errors[] = $langs->transnoentities('ErrorFieldRequired', $langs->transnoentities('PaymentMode'));
	} else {
		$paiementid = dol_getIdFromCode($db, $paiementcode, 'c_paiement', 'code', 'id', 1);
		if ($paiementid <= 0) {
			$errors[] = $langs->transnoentities('ErrorBadValueForParameter', $paiementcode, $langs->transnoentities('PaymentMode'));
		}
	}
	if (empty($datepaye)) {
		$errors[] = $langs->transnoentities('ErrorFieldRequired', $langs->transnoentities('Date'));
	}
	if (isModEnabled('bank')) {
		$account = new Account($db);
		if ($accountid <= 0) {
			$errors[] = $langs->transnoentities('ErrorFieldRequired', $langs->transnoentities('AccountToCredit'));
		} elseif ($account->fetch($accountid) <= 0) {
			$errors[] = $langs->transnoentities('ErrorRecordNotFound');
		} else {
			$bankcurrency = empty($account->currency_code) ? $conf->currency : $account->currency_code;
			if ($bankcurrency != $conf->currency) {
				$errors[] = $langs->transnoentities('QuickPaymentBankOtherCurrency', $account->label, $bankcurrency);
			}
			if (!empty($account->clos)) {
				$errors[] = $langs->transnoentities('QuickPaymentBankClosed', $account->label);
			}
		}
	}

	if (!empty($errors)) {
		quickPaymentJsonExit(array('success' => false, 'message' => implode('<br>', array_map('dol_escape_htmltag', array_unique($errors)))));
	}

	foreach ($payinvoices as $inv) {
		if ($datepaye < $inv->date) {
			$warnings[] = $langs->transnoentities('WarningPaymentDateLowerThanInvoiceDate', dol_print_date($datepaye, 'day'), dol_print_date($inv->date, 'day'), $inv->ref);
		}
	}

	$thirdparty = new Societe($db);
	if ($invoice->socid > 0) {
		$thirdparty->fetch($invoice->socid);
	}

	$db->begin();
	$error = 0;

	$paiement = new Paiement($db);
	$paiement->datepaye = $datepaye;
	$paiement->amounts = $amounts;
	$paiement->multicurrency_amounts = array();
	$paiement->multicurrency_code = array();
	$paiement->multicurrency_tx = array();
	foreach ($payinvoices as $id => $inv) {
		$paiement->multicurrency_code[$id] = $inv->multicurrency_code;
		$paiement->multicurrency_tx[$id] = $inv->multicurrency_tx;
	}
	$paiement->paiementid = $paiementid;
	$paiement->paiementcode = $paiementcode;
	$paiement->num_payment = $num_paiement;
	$paiement->note_private = $comment;
	$paiement->fk_account = $accountid;

	// closepaidinvoices = 1: each invoice is classified as paid when its remainder to pay becomes 0
	$paiement_id = $paiement->create($user, 1, $thirdparty);
	if ($paiement_id < 0) {
		$error++;
	}

	if (!$error && isModEnabled('bank')) {
		$result = $paiement->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $accountid, $chqemetteur, $chqbank);
		if ($result < 0) {
			$error++;
		}
	}

	if ($error) {
		$db->rollback();
		$errmsgs = array_filter(array_merge(array($langs->transnoentities($paiement->error)), $paiement->errors));
		if (empty($errmsgs)) {
			$errmsgs = array($langs->transnoentities('Error'));
		}
		dol_syslog('quickpayment: payment creation failed for invoices '.implode(',', array_keys($amounts)).': '.implode(', ', $errmsgs), LOG_ERR);
		quickPaymentJsonExit(array('success' => false, 'message' => implode('<br>', array_map('dol_escape_htmltag', $errmsgs))));
	}

	$db->commit();

	$paiement->fetch($paiement_id);

	// Reload invoices to return their new status
	$resultinvoices = array();
	$nbpaid = 0;
	foreach (array_keys($amounts) as $id) {
		$inv = new Facture($db);
		$inv->fetch($id);
		$ispaid = (!empty($inv->paye) || (int) $inv->status == Facture::STATUS_CLOSED);
		if ($ispaid) {
			$nbpaid++;
		}
		$resultinvoices[] = array(
			'id' => (int) $inv->id,
			'paid' => $ispaid ? 1 : 0,
			'remaintopay_label' => price($inv->getRemainToPay(0), 0, $langs, 0, -1, 'MT', $conf->currency),
			'status_html' => $inv->getLibStatut(5, $inv->getSommePaiement() + $inv->getSumDepositsUsed() + $inv->getSumCreditNotesUsed()),
		);
	}

	quickPaymentJsonExit(array(
		'success' => true,
		'message' => $langs->transnoentities('QuickPaymentSaved', $paiement->ref, price(array_sum($amounts), 0, $langs, 0, -1, 'MT', $conf->currency), count($resultinvoices), $nbpaid),
		'warnings' => $warnings,
		'payment_ref' => $paiement->ref,
		'payment_url' => DOL_URL_ROOT.'/compta/paiement/card.php?id='.((int) $paiement_id),
		'invoices' => $resultinvoices,
	));
}

quickPaymentJsonExit(array('success' => false, 'message' => $langs->transnoentities('ErrorBadParameters')), 400);
