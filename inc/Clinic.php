<?php

/**
 * Clinic features that need more than plain table reads and writes:
 * appointment billing, part payments, point of sale, quick bills, stock,
 * boarding check-out, vendor consignment, imports and exports, PDFs and the
 * optional AI helpers. Rpc::dispatch() asks this class first; anything it
 * does not handle falls back to the generic routes.
 */
final class ClinicRpc
{
    const SKIP = "\0skip";

    /** @var array */
    private static $user;
    /** @var int */
    private static $cid;

    public static function handle($channel, array $args, array $body, array $user)
    {
        self::$user = $user;
        self::$cid = (int) $user['clinic_id'];
        $a = isset($args[0]) ? $args[0] : null;
        $b = isset($args[1]) ? $args[1] : null;
        $p = is_array($a) ? $a : array();
        $file = isset($body['dialogFilePath']) && is_string($body['dialogFilePath']) ? $body['dialogFilePath'] : null;

        switch ($channel) {
            // ------------------------------------------------ settings and account
            case 'get-first-time-fee':
                $fee = (float) Rpc::setting($user, 'first_time_fee', '0');
                return array('success' => true, 'firstTimeFee' => $fee, 'fee' => $fee);
            case 'list-plans':
                return array('success' => true, 'data' => array(self::plan()));
            case 'select-plan':
                Rpc::saveSetting($user, 'plan', 'self-hosted');
                return array('success' => true, 'message' => 'Your clinic is ready.');
            case 'list-my-payment-submissions':
            case 'list-bank-accounts':
                return array('success' => true, 'data' => array(), 'total' => 0, 'totalPages' => 1);
            case 'submit-payment-proof':
                return array('success' => false, 'message' => 'This clinic runs on its own server, so there is nothing to pay for here.');
            case 'get-my-clinic':
                return self::myClinic();
            case 'switch-clinic':
                $id = isset($p['clinicId']) ? (int) $p['clinicId'] : (int) $a;
                if ($id !== self::$cid) {
                    throw new RpcError('Your account belongs to one clinic only.');
                }
                return array('success' => true, 'user' => $user);
            case 'invite-user':
            case 'resend-invitation':
                return array('success' => false, 'message' =>
                    'Email invitations need an email service, which this server does not have. Use Add User to create the account and share the password with your colleague.');
            case 'revoke-invitation':
                return array('success' => true, 'message' => 'Invitation removed');
            case 'list-invitations':
                return array('success' => true, 'data' => array(), 'total' => 0, 'totalPages' => 1, 'page' => 1);
            case 'create-client-portal-account':
                return self::portalAccount($a, $b, isset($args[2]) ? $args[2] : null);

            case 'branding-get':
            case 'get-branding-settings':
                return self::brandingRead();
            case 'branding-update':
            case 'set-branding-settings':
                return self::brandingSave($p);

            // ------------------------------------------------ appointments
            case 'get-appointments':
                return self::appointments($a);
            case 'create-appointment':
                return self::createAppointment($p);
            case 'update-appointment':
                return self::updateAppointment($p);
            case 'delete-appointment':
                return self::deleteAppointment(is_array($a) ? self::pick($a, array('appointmentId', 'appointment_id', 'id')) : $a);
            case 'get-appointment-for-billing':
                return self::appointmentForBilling($a);
            case 'add-service-to-appointment':
                return self::addAppointmentService($p);
            case 'remove-appointment-service':
                $row = Rpc::requireRow('appointment_services', is_array($a) ? self::pick($a, array('id')) : $a, $user);
                self::assertUnpaid($row['appointment_id']);
                Db::delete('appointment_services', 'id = :id AND clinic_id = :cid', array('id' => $row['id'], 'cid' => self::$cid));
                self::syncAppointment($row['appointment_id']);
                return array('success' => true, 'message' => 'Service removed');
            case 'get-appointment-products':
                return array('success' => true, 'data' => self::appointmentProducts($a, true));
            case 'get-appointment-products-display':
                return array('success' => true, 'data' => self::appointmentProducts($a, false));
            case 'add-appointment-product':
                return self::addAppointmentProduct($p);
            case 'remove-appointment-product':
                return self::removeAppointmentProduct(self::pick($p, array('appointmentProductId', 'id')));
            case 'deduct-appointment-inventory':
                return self::deductInventory($p);
            case 'get-appointment-inventory-usage':
                return array('success' => true, 'data' => self::inventoryUsage($a));
            case 'get-appointment-prediscount':
            case 'save-appointment-prediscount':
            case 'remove-appointment-prediscount':
                return self::prediscount($channel, $p);
            case 'update-appointment-payment-status':
                return self::setPaymentStatus($a, (string) $b);
            case 'get-appointment-payment-details':
                return self::paymentDetails($a);
            case 'get-appointment-invoice-payload':
                $bill = self::appointmentBill(self::requireAppointment($a));
                return array('success' => true, 'payload' => array(
                    'line_items' => $bill['lines'], 'subtotal' => $bill['gross'],
                    'coupon_discount' => $bill['coupon_discount'], 'manual_discount' => $bill['manual_discount'],
                    'finalTotal' => $bill['final'],
                ));
            case 'record-appointment-payment':
                return self::recordAppointmentPayment($p);
            case 'reprint-appointment-invoice':
            case 'generate-appointment-invoice':
                return self::reprintAppointmentInvoice(is_array($a) ? self::pick($a, array('appointmentId', 'appointment_id', 'id')) : $a);
            case 'pay-all-client-appointments':
                return self::payAllAppointments($p);

            // ------------------------------------------------ payments, POS and quick bills
            case 'retrieve-coupons':
                $out = Rpc::generic('list', 'coupons', array('key' => 'coupons'), $a, $b, $args, $user);
                $today = date('Y-m-d');
                foreach ($out['data'] as &$c) {
                    $c['is_active_status'] = (int) $c['is_active'] === 1
                        && (empty($c['start_date']) || substr($c['start_date'], 0, 10) <= $today)
                        && (empty($c['expiry_date']) || substr($c['expiry_date'], 0, 10) >= $today)
                        && ((int) $c['usage_limit'] === 0 || (int) $c['times_used'] < (int) $c['usage_limit']);
                }
                unset($c);
                $out['coupons'] = $out['data'];
                return $out;
            case 'apply-coupon':
                $c = self::coupon(is_array($a) ? self::pick($a, array('code', 'couponCode')) : $a);
                return array('success' => true, 'coupon' => (int) $c['id'], 'discountAmount' => (float) $c['discount_value'],
                    'discountType' => strtoupper((string) $c['discount_type']));
            case 'get-payments-list':
                return self::paymentsList($p);
            case 'get-client-unpaid-summary':
                return self::unpaidAppointmentClients($p);
            case 'get-quick-bill-unpaid-clients':
                return self::unpaidBillClients('QUICK', $p);
            case 'get-product-billing-unpaid-clients':
                return self::unpaidBillClients('POS', $p);
            case 'get-quick-bill-unpaid-detail':
                return array('success' => true, 'quick_bills' => self::unpaidBills('QUICK', $a));
            case 'get-product-billing-unpaid-detail':
                return array('success' => true, 'billings' => self::unpaidBills('POS', $a));
            case 'pay-all-client-quick-bills':
                $r = self::payAllBills('QUICK', $p);
                return array('success' => true, 'quickBillCount' => $r[0], 'totalPaid' => $r[1]);
            case 'pay-all-client-billing':
                $r = self::payAllBills('POS', $p);
                return array('success' => true, 'billingCount' => $r[0], 'totalPaid' => $r[1]);
            case 'generate-client-unpaid-ledger':
                return self::unpaidLedger(isset($p['client']) && is_array($p['client']) ? $p['client'] : $p);
            case 'complete-payment':
                return self::completePayment($p, false);
            case 'preview-billing-invoice':
                return self::completePayment($p, true);
            case 'generate-quick-bill':
                return self::saveQuickBill($p, null);
            case 'update-quick-bill':
                return self::saveQuickBill($p, self::pick($p, array('id')));
            case 'get-quick-bills':
                return self::quickBills($p);
            case 'delete-quick-bill':
                self::deleteBill(is_array($a) ? self::pick($a, array('id')) : $a);
                return array('success' => true, 'message' => 'Quick bill deleted');
            case 'get-products-transactions':
                return self::productTransactions($p);
            case 'delete-product-transaction':
                return self::returnProduct($p);
            case 'delete-transaction':
                return self::deleteTransaction($p);
            case 'get-expenses-list':
                return self::expensesList($p);
            case 'print-pos-slip':
                return self::posSlip($p);

            // ------------------------------------------------ boarding
            case 'boarding-add-cage-type':
                return self::addCageType($p);
            case 'boarding-update-cage-type':
                return self::updateCageType($p);
            case 'boarding-get-free-units':
                return array('success' => true, 'units' => self::cageUnits(true));
            case 'boarding-get-cage-units-with-status':
                $units = self::cageUnits(false);
                return array('success' => true, 'units' => $units, 'data' => $units);
            case 'boarding-get-active-stays':
                $stays = self::stays('s.date_out IS NULL');
                return array('success' => true, 'stays' => $stays, 'data' => $stays);
            case 'boarding-get-stay':
                $stays = self::stays('s.id = '.(int) (is_array($a) ? self::pick($a, array('stay_id', 'id')) : $a));
                return array('success' => $stays !== array(), 'data' => $stays ? $stays[0] : null, 'stay' => $stays ? $stays[0] : null);
            case 'boarding-get-stays-for-pet':
                $stays = self::stays('s.pet_id = '.(int) (is_array($a) ? self::pick($a, array('pet_id', 'id')) : $a));
                return array('success' => true, 'stays' => $stays, 'data' => $stays);
            case 'boarding-create-stay':
                return self::createStay($p);
            case 'boarding-checkout-stay':
                $stay = self::requireStay(self::pick($p, array('stay_id', 'id')));
                if (empty($stay['date_out'])) {
                    Db::run("UPDATE boarding_stays SET date_out = ?, status = 'CHECKED_OUT' WHERE id = ? AND clinic_id = ?",
                        array(date('Y-m-d H:i:s'), $stay['id'], self::$cid));
                }
                return array('success' => true, 'message' => 'Checked out');
            case 'boarding-get-settings':
                $row = Db::one('SELECT * FROM boarding_settings WHERE clinic_id = ? ORDER BY id LIMIT 1', array(self::$cid));
                $row = $row ?: array('feeding_interval_minutes' => 480, 'monitoring_interval_minutes' => 60);
                return array('success' => true, 'settings' => $row, 'data' => $row);
            case 'boarding-get-care-log':
                return self::careLog($a);
            case 'boarding-log-feeding':
                return self::logCare('FEEDING', $p);
            case 'boarding-log-medication-administered':
                return self::logCare('MEDICATION', $p);
            case 'boarding-add-medication':
                $stay = self::requireStay(self::pick($p, array('stay_id')));
                $row = Rpc::cleanData('boarding_medications', $p);
                $row['stay_id'] = $stay['id'];
                $row['clinic_id'] = self::$cid;
                $row['is_active'] = 1;
                $row['started_at'] = date('Y-m-d H:i:s');
                Rpc::checkReferences('boarding_medications', $row, $user);
                $id = Db::insert('boarding_medications', $row);
                return array('success' => true, 'id' => $id, 'message' => 'Medication added');
            case 'boarding-discontinue-medication':
                $id = is_array($a) ? self::pick($a, array('medication_id', 'id')) : $a;
                Db::run('UPDATE boarding_medications SET is_active = 0, discontinued_at = ? WHERE id = ? AND clinic_id = ?',
                    array(date('Y-m-d H:i:s'), $id, self::$cid));
                return array('success' => true, 'message' => 'Medication discontinued');
            case 'boarding-get-vitals-history':
                $notes = Db::all('SELECT * FROM soap_notes WHERE boarding_stay_id = ? AND clinic_id = ? ORDER BY id DESC',
                    array(is_array($a) ? self::pick($a, array('stay_id')) : $a, self::$cid));
                return array('success' => true, 'notes' => $notes, 'data' => $notes);
            case 'boarding-has-vitals-check':
                $row = Db::one('SELECT id FROM soap_notes WHERE boarding_stay_id = ? AND clinic_id = ? LIMIT 1',
                    array(is_array($a) ? self::pick($a, array('stay_id')) : $a, self::$cid));
                return array('success' => true, 'hasVitalsCheck' => $row !== null);
            case 'boarding-preview-checkout-billing':
                $stay = self::requireStay(is_array($a) ? self::pick($a, array('stay_id')) : $a);
                return array('success' => true) + self::stayCharges($stay);
            case 'record-boarding-payment':
                return self::recordBoardingPayment($p);
            case 'boarding-preview-checkout-invoice':
            case 'boarding-print-checkout-invoice':
            case 'boarding-save-checkout-invoice':
                return self::stayInvoice($p, $channel === 'boarding-save-checkout-invoice');
            case 'boarding-preview-consent-form':
            case 'boarding-print-consent-form':
                return self::consentForm(is_array($a) ? self::pick($a, array('stay_id', 'id')) : $a);
            case 'boarding-preview-daily-summary':
            case 'boarding-print-daily-summary':
                return self::dailySummary($p);
            case 'boarding-preview-hospitalization-summary':
            case 'boarding-print-hospitalization-summary':
                return self::hospitalizationSummary(is_array($a) ? self::pick($a, array('stay_id', 'id')) : $a);

            // ------------------------------------------------ vendors
            case 'get-vendor-consignment-period-summary':
                return self::consignmentSummary($p);
            case 'get-vendor-settlement-preview':
                return array('success' => true, 'data' => self::settlementPreview($p));
            case 'create-vendor-settlement':
                return self::createSettlement($p);
            case 'retrieve-vendor-settlements':
                return self::settlements($a);
            case 'retrieve-vendors':
            case 'retrieve-vendors-page':
                $out = Rpc::generic('list', 'vendors', array('key' => 'vendors'), $a, $b, $args, $user);
                $out['data'] = $out['vendors'] = self::vendorTotals($out['data']);
                return $out;
            case 'add-vendor-purchase':
                return self::addVendorPurchase($p);

            // ------------------------------------------------ products import, export, files
            case 'scan-products-csv':
                return self::scanProductsCsv($file);
            case 'confirm-products-import':
                return self::confirmProductsImport(is_array($a) ? $a : array());
            case 'export-data':
                return self::exportData($p);
            case 'open-file-dialog':
                $path = self::uploadedPath($file);
                return array('success' => true, 'filePath' => basename($path), 'fileName' => basename($path));
            case 'import-data':
                return self::importData(is_array($a) ? self::pick($a, array('filePath', 'path')) : $a);
            case 'pick-logo-file-select':
                $path = self::uploadedPath($file);
                return array('success' => true, 'dataUrl' => self::dataUrl($path));
            case 'branding-upload-logo':
            case 'upload-form-page-image':
                $name = self::saveDataUrl(is_array($a) ? self::pick($a, array('dataUrl')) : $a);
                return array('success' => true, 'url' => '/serve-file?path='.rawurlencode($name).'&inline=1', 'path' => $name);
            case 'get-logo-preview':
                $path = self::localFile(is_array($a) ? self::pick($a, array('path', 'logoPath')) : $a);
                return array('success' => $path !== null, 'dataUrl' => $path !== null ? self::dataUrl($path) : null);

            // ------------------------------------------------ records and documents
            case 'records-get-recent-visit-summary':
                return self::recentVisit($a);
            case 'records-get-soap-tests-advised':
                $rows = Db::all('SELECT test_name FROM pv_soap_tests WHERE soap_note_id = ? AND clinic_id = ? ORDER BY id',
                    array(is_array($a) ? self::pick($a, array('soap_note_id', 'id')) : $a, self::$cid));
                return array('success' => true, 'data' => $rows);
            case 'records-set-soap-tests-advised':
                return self::setSoapTests($p);
            case 'generate-prescription-pdf':
                return self::prescriptionPdf($p);
            case 'print-lab-slip':
                return self::labSlip($p);
            case 'download-expense-pdf':
                return self::expensePdf($p);
            case 'print-filled-form':
                // The browser prints the filled form itself (see web-preload.js).
                return array('success' => true);

            // ------------------------------------------------ AI helpers
            case 'refine-soap-text':
                return self::refineSoap($p);
            case 'refine-reminder-note':
                return self::refineReminder($p);
            case 'scan-product-image':
                return self::scanProductImage($p);
        }
        return self::SKIP;
    }

    // =================================================================== helpers

    private static function pick($p, array $keys)
    {
        if (!is_array($p)) {
            return $p;
        }
        foreach ($keys as $k) {
            if (isset($p[$k]) && $p[$k] !== '') {
                return $p[$k];
            }
        }
        return null;
    }

    private static function money($v)
    {
        return round((float) $v, 2);
    }

    private static function now()
    {
        return date('Y-m-d H:i:s');
    }

    private static function clinicName()
    {
        $s = Rpc::settingsRow(self::$cid);
        if ($s && !empty($s['clinic_name'])) {
            return $s['clinic_name'];
        }
        $c = Db::one('SELECT clinic_name FROM clinics WHERE id = ?', array(self::$cid));
        return $c ? $c['clinic_name'] : 'PodVet';
    }

    /** Status stored on a bill: PAID / PARTIALLY_PAID / UNPAID. */
    private static function statusFor($final, $paid)
    {
        if ($paid <= 0.004) {
            return $final <= 0.004 ? 'PAID' : 'UNPAID';
        }
        return $paid + 0.5 >= $final ? 'PAID' : 'PARTIALLY_PAID';
    }

    /** The label the screens show. */
    private static function label($status)
    {
        $s = strtoupper(str_replace(' ', '_', (string) $status));
        if ($s === 'PAID') {
            return 'Paid';
        }
        return $s === 'PARTIALLY_PAID' ? 'Partially Paid' : 'Unpaid';
    }

    private static function modeForDb($mode)
    {
        $mode = trim((string) $mode);
        if ($mode === '') {
            $mode = 'Cash';
        }
        if (Db::isSqlite()) {
            return $mode;
        }
        $m = strtoupper(str_replace(' ', '_', $mode));
        return in_array($m, array('CASH', 'CARD', 'BANK_TRANSFER'), true) ? $m : 'CASH';
    }

    private static function inClause(array $ids)
    {
        return $ids === array() ? '(NULL)' : '('.implode(',', array_map('intval', $ids)).')';
    }

    private static function transaction($fn)
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $out = $fn();
            $pdo->commit();
            return $out;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------------ stock

    private static function product($id)
    {
        $row = Db::one('SELECT * FROM products WHERE id = ? AND clinic_id = ?', array($id, self::$cid));
        if ($row === null) {
            throw new RpcError('Product not found.');
        }
        return $row;
    }

    private static function takeStock($productId, $qty)
    {
        $qty = (float) $qty;
        if ($qty <= 0) {
            throw new RpcError('Enter a quantity greater than 0.');
        }
        $p = self::product($productId);
        if ((float) $p['quantity'] + 0.0001 < $qty) {
            throw new RpcError('Only '.self::qty($p['quantity']).' of '.$p['name'].' left in stock.');
        }
        Db::run('UPDATE products SET quantity = quantity - ? WHERE id = ? AND clinic_id = ?', array($qty, $p['id'], self::$cid));
        return $p;
    }

    private static function returnStock($productId, $qty)
    {
        if ($productId) {
            Db::run('UPDATE products SET quantity = quantity + ? WHERE id = ? AND clinic_id = ?', array((float) $qty, $productId, self::$cid));
        }
    }

    private static function qty($v)
    {
        $v = (float) $v;
        return floor($v) == $v ? (string) (int) $v : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    // ------------------------------------------------------------------ coupons

    private static function coupon($code)
    {
        $code = trim((string) $code);
        if ($code === '') {
            throw new RpcError('Enter a coupon code.');
        }
        $c = Db::one('SELECT * FROM coupons WHERE clinic_id = ? AND UPPER(code) = UPPER(?)', array(self::$cid, $code));
        $today = date('Y-m-d');
        if ($c === null || (isset($c['is_active']) && (int) $c['is_active'] === 0)) {
            throw new RpcError('This coupon code is not valid.');
        }
        if (!empty($c['start_date']) && substr($c['start_date'], 0, 10) > $today) {
            throw new RpcError('This coupon is not active yet.');
        }
        if (!empty($c['expiry_date']) && substr($c['expiry_date'], 0, 10) < $today) {
            throw new RpcError('This coupon has expired.');
        }
        if ((int) $c['usage_limit'] > 0 && (int) $c['times_used'] >= (int) $c['usage_limit']) {
            throw new RpcError('This coupon has been used the maximum number of times.');
        }
        return $c;
    }

    private static function couponAmount($c, $base)
    {
        if ($c === null || $base <= 0) {
            return 0.0;
        }
        $v = (float) $c['discount_value'];
        $amt = strtoupper((string) $c['discount_type']) === 'PERCENT' ? $base * $v / 100 : $v;
        return self::money(min($base, max(0, $amt)));
    }

    private static function useCoupon($c)
    {
        if ($c !== null) {
            Db::run('UPDATE coupons SET times_used = COALESCE(times_used, 0) + 1 WHERE id = ? AND clinic_id = ?', array($c['id'], self::$cid));
        }
    }

    // ------------------------------------------------------------------ bills and payments

    private static function bill($id)
    {
        $row = Db::one('SELECT * FROM billing WHERE id = ? AND clinic_id = ?', array($id, self::$cid));
        if ($row === null) {
            throw new RpcError('Bill not found.');
        }
        return $row;
    }

    private static function createBill(array $data)
    {
        $data['clinic_id'] = self::$cid;
        $data['created_at'] = self::now();
        $data['amount_paid'] = 0;
        $data['status'] = self::statusFor($data['final_total'], 0);
        $id = Db::insert('billing', $data);
        $prefix = array('POS' => 'INV', 'QUICK' => 'QB', 'APPOINTMENT' => 'APT', 'BOARDING' => 'BRD');
        $type = isset($data['bill_type']) ? $data['bill_type'] : 'POS';
        Db::run('UPDATE billing SET invoice_no = ? WHERE id = ?', array(
            (isset($prefix[$type]) ? $prefix[$type] : 'INV').'-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT), $id,
        ));
        return $id;
    }

    private static function addItem($billingId, $name, $qty, $price, $productId = null, $type = 'product')
    {
        Db::insert('billing_items', array(
            'clinic_id' => self::$cid, 'billing_id' => $billingId, 'product_id' => $productId ?: null,
            'name' => (string) $name, 'quantity' => (float) $qty, 'price' => self::money($price),
            'total' => self::money((float) $qty * (float) $price), 'item_type' => $type,
        ));
    }

    private static function addPayment($billingId, $amount, $mode)
    {
        $amount = self::money($amount);
        if ($amount > 0) {
            Db::insert('pv_payments', array(
                'clinic_id' => self::$cid, 'billing_id' => $billingId, 'amount' => $amount,
                'payment_mode' => trim((string) $mode) !== '' ? trim((string) $mode) : 'Cash',
                'created_by' => self::$user['id'], 'created_at' => self::now(),
            ));
            Db::run('UPDATE billing SET payment_mode = ? WHERE id = ? AND clinic_id = ?', array(self::modeForDb($mode), $billingId, self::$cid));
        }
        self::refreshBill($billingId);
        return $amount;
    }

    /** Re-total a bill from its payments and keep the stored status right. */
    private static function refreshBill($billingId, $final = null)
    {
        $bill = self::bill($billingId);
        $paid = (float) Db::one('SELECT COALESCE(SUM(amount), 0) AS s FROM pv_payments WHERE billing_id = ? AND clinic_id = ?',
            array($billingId, self::$cid))['s'];
        $final = $final === null ? (float) $bill['final_total'] : (float) $final;
        Db::run('UPDATE billing SET amount_paid = ?, final_total = ?, status = ? WHERE id = ? AND clinic_id = ?',
            array(self::money($paid), self::money($final), self::statusFor($final, $paid), $billingId, self::$cid));
        return array($final, $paid);
    }

    private static function payments($billingId)
    {
        return Db::all('SELECT amount, payment_mode, created_at AS date FROM pv_payments WHERE billing_id = ? AND clinic_id = ? ORDER BY id',
            array($billingId, self::$cid));
    }

    private static function paymentSummary($billingId)
    {
        $by = array();
        foreach (self::payments($billingId) as $p) {
            $m = $p['payment_mode'] ?: 'Cash';
            $by[$m] = (isset($by[$m]) ? $by[$m] : 0) + (float) $p['amount'];
        }
        $parts = array();
        foreach ($by as $m => $v) {
            $parts[] = $m.': Rs '.number_format($v);
        }
        return implode(', ', $parts);
    }

    private static function billItems($billingId)
    {
        return Db::all('SELECT id, product_id, name, quantity, price, total, item_type FROM billing_items WHERE billing_id = ? AND clinic_id = ? ORDER BY id',
            array($billingId, self::$cid));
    }

    /** Delete a POS or quick bill and put its products back on the shelf. */
    private static function deleteBill($id)
    {
        $bill = self::bill($id);
        if ($bill['bill_type'] === 'APPOINTMENT' || $bill['bill_type'] === 'BOARDING') {
            throw new RpcError('This bill belongs to an appointment or a boarding stay and cannot be deleted here.');
        }
        self::transaction(function () use ($bill) {
            foreach (self::billItems($bill['id']) as $it) {
                self::returnStock($it['product_id'], $it['quantity']);
            }
            Db::delete('pv_payments', 'billing_id = :b AND clinic_id = :c', array('b' => $bill['id'], 'c' => self::$cid));
            Db::delete('billing_items', 'billing_id = :b AND clinic_id = :c', array('b' => $bill['id'], 'c' => self::$cid));
            Db::delete('billing', 'id = :b AND clinic_id = :c', array('b' => $bill['id'], 'c' => self::$cid));
        });
    }

    // =================================================================== account

    private static function plan()
    {
        return array('id' => 'self-hosted', 'name' => 'PodVet (your own server)', 'priceMonthly' => 0,
            'trialDays' => 0, 'currency' => 'Rs', 'features' => array('Every feature included', 'No monthly fee'));
    }

    private static function myClinic()
    {
        $c = Db::one('SELECT * FROM clinics WHERE id = ?', array(self::$cid));
        $c = $c ?: array('id' => self::$cid);
        $plan = self::plan();
        $c['subscription'] = array('status' => 'active', 'plan' => $plan, 'trialEndsAt' => null,
            'currentPeriodEnd' => null, 'cancelAtPeriodEnd' => false);
        $c['pendingPaymentSubmission'] = null;
        return array('success' => true, 'data' => $c);
    }

    const BRANDING_FIELDS = array(
        'clinicName' => 'clinic_name', 'color' => 'brand_color', 'address' => 'address', 'phone' => 'phone',
        'groupProductsOnInvoice' => 'group_products_on_invoice', 'logoUrl' => 'logo_url', 'tagline' => 'tagline',
        'bankName' => 'bank_name', 'bankAccount' => 'bank_account_number',
    );
    const POS_FIELDS = array(
        'showLogo' => 'pos_show_logo', 'showPhone' => 'pos_show_clinic_phone', 'showClientPhone' => 'pos_show_client_phone',
        'showVet' => 'pos_show_vet_name', 'showAddress' => 'pos_show_address', 'showBank' => 'pos_show_bank_details',
    );

    /** Branding in both shapes the screens read: camelCase under branding, raw columns under data. */
    private static function brandingRead()
    {
        $s = Rpc::settingsRow(self::$cid) ?: array();
        $b = array();
        foreach (self::BRANDING_FIELDS as $camel => $col) {
            $b[$camel] = isset($s[$col]) ? $s[$col] : null;
        }
        if (empty($b['clinicName'])) {
            $b['clinicName'] = self::clinicName();
        }
        $b['groupProductsOnInvoice'] = !empty($b['groupProductsOnInvoice']);
        $b['logoPath'] = $b['logoUrl'];
        $b['logoDataUrl'] = $b['logoUrl'];
        $pos = array();
        foreach (self::POS_FIELDS as $camel => $col) {
            $pos[$camel] = !isset($s[$col]) || $s[$col] === null ? true : (bool) (int) $s[$col];
        }
        $pos['headerStyle'] = Rpc::setting(self::$user, 'pos_header_style', 'clinicName');
        $b['pos'] = $pos;
        return array('success' => true, 'branding' => $b, 'data' => $s, 'settings' => $s);
    }

    private static function brandingSave(array $p)
    {
        $data = $p;
        foreach (self::BRANDING_FIELDS as $camel => $col) {
            if (array_key_exists($camel, $p)) {
                $data[$col] = is_bool($p[$camel]) ? (int) $p[$camel] : $p[$camel];
            }
        }
        if (isset($p['pos']) && is_array($p['pos'])) {
            foreach (self::POS_FIELDS as $camel => $col) {
                if (array_key_exists($camel, $p['pos'])) {
                    $data[$col] = $p['pos'][$camel] ? 1 : 0;
                }
            }
            if (isset($p['pos']['headerStyle']) && is_string($p['pos']['headerStyle'])) {
                Rpc::requirePrivileged(self::$user);
                Rpc::saveSetting(self::$user, 'pos_header_style', substr($p['pos']['headerStyle'], 0, 40));
            }
        }
        return Rpc::saveBranding(array($data), self::$user);
    }

    /** Portal login for a pet owner. A password is generated when none is given. */
    private static function portalAccount($clientId, $email, $password)
    {
        if (is_array($clientId)) {
            $email = self::pick($clientId, array('email'));
            $password = self::pick($clientId, array('password'));
            $clientId = self::pick($clientId, array('clientId', 'client_id'));
        }
        $client = Rpc::requireRow('clients', $clientId, self::$user);
        $email = strtolower(trim((string) $email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RpcError('Enter a valid email address.');
        }
        if ($password === null || $password === '') {
            $password = substr(str_replace(array('+', '/', '='), '', base64_encode(random_bytes(12))), 0, 10);
        } elseif (strlen((string) $password) < Rpc::MIN_PASSWORD) {
            throw new RpcError('The password must be at least '.Rpc::MIN_PASSWORD.' characters.');
        }
        if (Db::one('SELECT id FROM client_accounts WHERE email = ? AND clinic_id = ?', array($email, self::$cid))) {
            throw new RpcError('A portal account already uses this email.');
        }
        Db::insert('client_accounts', array(
            'clinic_id' => self::$cid, 'client_id' => $client['id'], 'email' => $email,
            'password_hash' => password_hash((string) $password, PASSWORD_DEFAULT),
            'full_name' => $client['client_name'], 'phone' => $client['contact_number'], 'is_active' => 1,
        ));
        return array('success' => true, 'message' => 'Portal account created',
            'data' => array('email' => $email, 'password' => (string) $password, 'portalPath' => '/customers'));
    }

    // =================================================================== appointments

    private static function requireAppointment($id)
    {
        if (is_array($id)) {
            $id = self::pick($id, array('appointmentId', 'appointment_id', 'id'));
        }
        return Rpc::requireRow('appointments', $id, self::$user);
    }

    private static function services($apptId)
    {
        return Db::all('SELECT * FROM appointment_services WHERE appointment_id = ? AND clinic_id = ? ORDER BY id',
            array($apptId, self::$cid));
    }

    /** List appointments; the screen sends its filters as a query string. */
    private static function appointments($query)
    {
        $f = array();
        if (is_string($query)) {
            parse_str($query, $f);
        } elseif (is_array($query)) {
            $f = $query;
        }
        list($page, $limit) = Rpc::paging(array('page' => isset($f['page']) ? $f['page'] : 1, 'limit' => isset($f['limit']) ? $f['limit'] : 10));
        $where = array('a.clinic_id = :cid');
        $params = array('cid' => self::$cid);
        $search = trim(isset($f['search']) ? (string) $f['search'] : '');
        if ($search !== '') {
            $where[] = '(p.pet_name LIKE :q1 OR c.client_name LIKE :q2 OR c.contact_number LIKE :q3)';
            $params['q1'] = $params['q2'] = $params['q3'] = '%'.$search.'%';
        }
        if (!empty($f['service'])) {
            $where[] = 'EXISTS (SELECT 1 FROM appointment_services s WHERE s.appointment_id = a.id AND s.service_name = :svc)';
            $params['svc'] = (string) $f['service'];
        }
        if (!empty($f['status'])) {
            $where[] = 'UPPER(a.status) = UPPER(:st)';
            $params['st'] = (string) $f['status'];
        }
        if (!empty($f['doctor'])) {
            $where[] = 'a.doctor = :doc';
            $params['doc'] = (string) $f['doctor'];
        }
        if (!empty($f['paymentStatus'])) {
            $where[] = "COALESCE(a.billing_status, 'Unpaid') = :ps";
            $params['ps'] = (string) $f['paymentStatus'];
        }
        $date = isset($f['date']) ? (string) $f['date'] : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $date > '1971-01-01') {
            $where[] = 'a.appointment_date = :d';
            $params['d'] = $date;
        }
        $from = 'FROM appointments a LEFT JOIN pets p ON p.id = a.pet_id LEFT JOIN clients c ON c.id = a.client_id WHERE '.implode(' AND ', $where);
        $total = (int) Db::one('SELECT COUNT(*) AS n '.$from, $params)['n'];
        $rows = Db::all('SELECT a.* '.$from.' ORDER BY a.appointment_date DESC, a.appointment_time DESC, a.id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params);
        $rows = self::decorateAppointments($rows);
        return array('success' => true, 'appointments' => $rows, 'data' => $rows, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function decorateAppointments(array $rows)
    {
        if ($rows === array()) {
            return $rows;
        }
        $ids = array_column($rows, 'id');
        $svc = array();
        foreach (Db::all('SELECT * FROM appointment_services WHERE clinic_id = ? AND appointment_id IN '.self::inClause($ids).' ORDER BY id', array(self::$cid)) as $s) {
            $svc[$s['appointment_id']][] = $s;
        }
        $bills = array();
        foreach (Db::all("SELECT id, appointment_id FROM billing WHERE clinic_id = ? AND bill_type = 'APPOINTMENT' AND appointment_id IN ".self::inClause($ids), array(self::$cid)) as $b) {
            $bills[$b['appointment_id']] = $b['id'];
        }
        $rows = Rpc::enrich($rows, 'appointment_id');
        foreach ($rows as &$r) {
            $list = isset($svc[$r['id']]) ? $svc[$r['id']] : array();
            $names = array();
            $cost = 0.0;
            foreach ($list as $s) {
                $names[] = $s['service_name'];
                $cost += (float) $s['rate'] * max(1, (float) $s['quantity']);
            }
            $r['services'] = implode(', ', $names);
            $r['service_costs'] = self::money($cost);
            $r['total_amount'] = self::money($cost);
            $r['first_time_fee'] = (float) $r['first_time_fee'];
            $r['billing_status'] = $r['billing_status'] ?: 'Unpaid';
            $r['billing_id'] = isset($bills[$r['id']]) ? (int) $bills[$r['id']] : null;
        }
        unset($r);
        return $rows;
    }

    private static function createAppointment(array $p)
    {
        $pet = Rpc::requireRow('pets', self::pick($p, array('pet_id')), self::$user);
        if (empty($p['appointment_date'])) {
            throw new RpcError('Pick a date for the appointment.');
        }
        $services = isset($p['services']) && is_array($p['services']) ? $p['services'] : array();
        $isNew = Db::one('SELECT id FROM appointments WHERE client_id = ? AND clinic_id = ? LIMIT 1', array($pet['client_id'], self::$cid)) === null;
        $fee = ($isNew && empty($p['isBackfill'])) ? max(0, (float) self::pick($p, array('firstTimeFee'))) : 0;
        $id = self::transaction(function () use ($p, $pet, $services, $fee) {
            $row = Rpc::cleanData('appointments', $p);
            unset($row['billing_status'], $row['billing_status_manual']);
            $row['pet_id'] = $pet['id'];
            $row['client_id'] = $pet['client_id'];
            $row['first_time_fee'] = $fee;
            $row['billing_status'] = 'Unpaid';
            $row['sub_services'] = isset($p['sub_services']) ? json_encode($p['sub_services']) : null;
            $row['clinic_id'] = self::$cid;
            $row['created_at'] = self::now();
            if (empty($row['branch_id'])) {
                unset($row['branch_id']);
            }
            Rpc::checkReferences('appointments', $row, self::$user);
            $id = Db::insert('appointments', $row);
            foreach ($services as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $sid = self::pick($s, array('service_id', 'id'));
                $svc = $sid ? Db::one('SELECT * FROM services WHERE id = ? AND clinic_id = ?', array($sid, self::$cid)) : null;
                Db::insert('appointment_services', array(
                    'clinic_id' => self::$cid, 'appointment_id' => $id, 'service_id' => $svc ? $svc['id'] : null,
                    'service_name' => (string) (self::pick($s, array('name', 'service_name')) ?: ($svc ? $svc['name'] : 'Service')),
                    'quantity' => 1,
                    'rate' => self::money(isset($s['base_rate']) ? $s['base_rate'] : ($svc ? $svc['base_rate'] : 0)),
                ));
            }
            if (isset($p['reminder']) && is_array($p['reminder']) && !empty($p['reminder']['enabled'])) {
                $client = Db::one('SELECT * FROM clients WHERE id = ?', array($pet['client_id']));
                Db::insert('reminders', array(
                    'clinic_id' => self::$cid, 'entity_type' => 'appointment', 'entity_id' => $id,
                    'remind_on' => self::pick($p['reminder'], array('remind_on')), 'note' => self::pick($p['reminder'], array('note')),
                    'due_date' => $p['appointment_date'], 'doctor' => self::pick($p, array('doctor')),
                    'pet_name' => $pet['pet_name'], 'client_name' => $client ? $client['client_name'] : null,
                    'contact_number' => $client ? $client['contact_number'] : null, 'is_dismissed' => 0,
                ));
            }
            return $id;
        });
        return array('success' => true, 'isNewClient' => $isNew, 'id' => $id, 'appointmentId' => $id,
            'message' => 'Appointment created');
    }

    private static function updateAppointment(array $p)
    {
        $appt = self::requireAppointment($p);
        $data = Rpc::cleanData('appointments', $p);
        foreach (array('pet_id', 'client_id', 'billing_status', 'billing_status_manual', 'first_time_fee') as $k) {
            unset($data[$k]);
        }
        Rpc::checkReferences('appointments', $data, self::$user);
        Db::update('appointments', $data, 'id = :id AND clinic_id = :cid', array('id' => $appt['id'], 'cid' => self::$cid));
        return array('success' => true, 'message' => 'Appointment updated');
    }

    private static function deleteAppointment($id)
    {
        $appt = self::requireAppointment($id);
        $bill = self::appointmentBillRow($appt['id']);
        if ($bill !== null && (float) $bill['amount_paid'] > 0) {
            throw new RpcError('This appointment has payments recorded, so it cannot be deleted.');
        }
        self::transaction(function () use ($appt, $bill) {
            foreach (Db::all('SELECT * FROM appointment_products WHERE appointment_id = ? AND clinic_id = ? AND locked = 1', array($appt['id'], self::$cid)) as $ap) {
                self::returnStock($ap['product_id'], $ap['quantity']);
            }
            foreach (array('appointment_services', 'appointment_products', 'pv_inventory_usage') as $t) {
                Db::delete($t, 'appointment_id = :a AND clinic_id = :c', array('a' => $appt['id'], 'c' => self::$cid));
            }
            if ($bill !== null) {
                Db::delete('pv_payments', 'billing_id = :b AND clinic_id = :c', array('b' => $bill['id'], 'c' => self::$cid));
                Db::delete('billing', 'id = :b AND clinic_id = :c', array('b' => $bill['id'], 'c' => self::$cid));
            }
            Db::delete('appointments', 'id = :a AND clinic_id = :c', array('a' => $appt['id'], 'c' => self::$cid));
        });
        return array('success' => true, 'message' => 'Appointment deleted');
    }

    private static function appointmentForBilling($id)
    {
        $appt = self::requireAppointment($id);
        $appt = self::decorateAppointments(array($appt))[0];
        $list = array();
        foreach (self::services($appt['id']) as $s) {
            $svc = $s['service_id'] ? Db::one('SELECT category FROM services WHERE id = ?', array($s['service_id'])) : null;
            $list[] = array('id' => $s['id'], 'service_id' => $s['service_id'], 'service_name' => $s['service_name'],
                'name' => $s['service_name'], 'category' => $svc ? $svc['category'] : null,
                'base_rate' => (float) $s['rate'], 'rate' => (float) $s['rate'], 'quantity' => (float) $s['quantity']);
        }
        $appt['services'] = $list;
        return array('success' => true, 'appointment' => $appt, 'data' => $appt);
    }

    /** A paid appointment keeps its services as they were billed. */
    private static function assertUnpaid($apptId)
    {
        $bill = self::appointmentBillRow($apptId);
        if ($bill !== null && (float) $bill['amount_paid'] > 0) {
            throw new RpcError('Payments are already recorded for this appointment, so its services can no longer change.');
        }
    }

    private static function addAppointmentService(array $p)
    {
        $appt = self::requireAppointment($p);
        self::assertUnpaid($appt['id']);
        $svc = Rpc::requireRow('services', self::pick($p, array('serviceId', 'service_id')), self::$user);
        $id = Db::insert('appointment_services', array('clinic_id' => self::$cid, 'appointment_id' => $appt['id'],
            'service_id' => $svc['id'], 'service_name' => $svc['name'], 'quantity' => 1, 'rate' => (float) $svc['base_rate']));
        self::syncAppointment($appt['id']);
        return array('success' => true, 'id' => $id, 'message' => 'Service added');
    }

    private static function appointmentProducts($apptId, $unlockedOnly)
    {
        if (is_array($apptId)) {
            $apptId = self::pick($apptId, array('appointmentId', 'appointment_id', 'id'));
        }
        $rows = Db::all('SELECT ap.*, pr.name AS name, pr.quantity AS stock FROM appointment_products ap
            LEFT JOIN products pr ON pr.id = ap.product_id
            WHERE ap.appointment_id = ? AND ap.clinic_id = ?'.($unlockedOnly ? ' AND COALESCE(ap.locked, 0) = 0' : '').' ORDER BY ap.id',
            array($apptId, self::$cid));
        foreach ($rows as &$r) {
            $r['price'] = (float) $r['price'];
            $r['quantity'] = (float) $r['quantity'];
            $r['total'] = (float) $r['total'];
            $r['locked'] = (int) $r['locked'];
            $r['name'] = $r['name'] ?: 'Product';
        }
        unset($r);
        return $rows;
    }

    private static function addAppointmentProduct(array $p)
    {
        $appt = self::requireAppointment($p);
        $pr = self::product(self::pick($p, array('productId', 'product_id')));
        $qty = (float) self::pick($p, array('quantity'));
        if ($qty <= 0) {
            throw new RpcError('Enter a quantity greater than 0.');
        }
        $bill = self::appointmentBillRow($appt['id']);
        $id = self::transaction(function () use ($appt, $pr, $qty, $bill) {
            // Once a bill exists the product is sold straight away: stock goes
            // out now and the bill shows the extra amount still owed.
            if ($bill !== null) {
                self::takeStock($pr['id'], $qty);
            }
            Db::insert('appointment_products', array('clinic_id' => self::$cid, 'appointment_id' => $appt['id'],
                'product_id' => $pr['id'], 'quantity' => $qty, 'price' => (float) $pr['price'],
                'total' => self::money($qty * (float) $pr['price']), 'locked' => $bill !== null ? 1 : 0, 'created_at' => self::now()));
            $id = (int) Db::pdo()->lastInsertId();
            self::syncAppointment($appt['id']);
            return $id;
        });
        return array('success' => true, 'id' => $id, 'message' => 'Product added to appointment');
    }

    private static function removeAppointmentProduct($id)
    {
        $row = Rpc::requireRow('appointment_products', $id, self::$user);
        if ((int) $row['locked'] === 1) {
            throw new RpcError('This product is already billed. To take it back, use Payments > Products.');
        }
        Db::delete('appointment_products', 'id = :id AND clinic_id = :c', array('id' => $row['id'], 'c' => self::$cid));
        self::syncAppointment($row['appointment_id']);
        return array('success' => true, 'message' => 'Product removed');
    }

    private static function deductInventory(array $p)
    {
        $appt = self::requireAppointment($p);
        $qty = (float) self::pick($p, array('quantity'));
        $pid = self::pick($p, array('productId', 'product_id'));
        self::transaction(function () use ($appt, $qty, $pid) {
            self::takeStock($pid, $qty);
            Db::insert('pv_inventory_usage', array('clinic_id' => self::$cid, 'appointment_id' => $appt['id'],
                'product_id' => $pid, 'quantity' => $qty, 'created_by' => self::$user['id'], 'created_at' => self::now()));
        });
        return array('success' => true, 'message' => 'Stock deducted');
    }

    private static function inventoryUsage($apptId)
    {
        if (is_array($apptId)) {
            $apptId = self::pick($apptId, array('appointmentId', 'appointment_id', 'id'));
        }
        $rows = Db::all('SELECT u.product_id, pr.name AS product_name, pr.quantity AS stock_remaining, SUM(u.quantity) AS total_deducted,
                MAX(u.created_at) AS last_used
            FROM pv_inventory_usage u LEFT JOIN products pr ON pr.id = u.product_id
            WHERE u.appointment_id = ? AND u.clinic_id = ? GROUP BY u.product_id, pr.name, pr.quantity ORDER BY pr.name',
            array($apptId, self::$cid));
        foreach ($rows as &$r) {
            $r['name'] = $r['product_name'];
            $r['total_deducted'] = (float) $r['total_deducted'];
            $r['quantity'] = $r['total_deducted'];
            $r['stock_remaining'] = (float) $r['stock_remaining'];
        }
        unset($r);
        return $rows;
    }

    private static function appointmentBillRow($apptId)
    {
        return Db::one("SELECT * FROM billing WHERE appointment_id = ? AND clinic_id = ? AND (bill_type = 'APPOINTMENT' OR bill_type IS NULL) ORDER BY id LIMIT 1",
            array($apptId, self::$cid));
    }

    /**
     * Everything an appointment costs: its services, the new-client fee and
     * the products added to it, less the discount that is on the bill (or,
     * before any payment, the pre-payment discount).
     */
    private static function appointmentBill(array $appt)
    {
        $lines = array();
        $svcTotal = 0.0;
        $svcLines = array();
        foreach (self::services($appt['id']) as $s) {
            $q = max(1, (float) $s['quantity']);
            $t = self::money($q * (float) $s['rate']);
            $svcTotal += $t;
            $svcLines[] = array('name' => $s['service_name'], 'quantity' => $q, 'price' => (float) $s['rate'], 'total' => $t, 'rate' => (float) $s['rate']);
        }
        $fee = (float) $appt['first_time_fee'];
        if ($fee > 0) {
            $lines[] = array('name' => 'New Client Fee', 'quantity' => 1, 'price' => $fee, 'total' => $fee);
        }
        $lines = array_merge($lines, $svcLines);
        $products = array();
        $prodTotal = 0.0;
        foreach (self::appointmentProducts($appt['id'], false) as $ap) {
            $prodTotal += $ap['total'];
            $products[] = array('name' => $ap['name'], 'quantity' => $ap['quantity'], 'price' => $ap['price'], 'total' => $ap['total'],
                'product_id' => $ap['product_id'], 'locked' => $ap['locked']);
            $lines[] = array('name' => $ap['name'], 'quantity' => $ap['quantity'], 'price' => $ap['price'], 'total' => $ap['total']);
        }
        $apptFee = self::money($svcTotal + $fee);
        $gross = self::money($apptFee + $prodTotal);
        $bill = self::appointmentBillRow($appt['id']);
        $coupon = 0.0;
        $manual = 0.0;
        if ($bill !== null) {
            $coupon = (float) $bill['coupon_discount'];
            $manual = (float) $bill['manual_discount'];
            if ($coupon + $manual <= 0 && (float) $bill['discount'] > 0) {
                $manual = (float) $bill['discount'];
            }
        } elseif (!empty($appt['prediscount_type']) && (float) $appt['prediscount_value'] > 0) {
            $v = (float) $appt['prediscount_value'];
            $manual = strtoupper($appt['prediscount_type']) === 'PERCENT' ? round($gross * $v / 100) : $v;
        }
        $manual = min($manual, max(0, $gross - $coupon));
        $final = self::money(max(0, $gross - $coupon - $manual));
        $paid = $bill !== null ? (float) $bill['amount_paid'] : 0.0;
        return array('lines' => $lines, 'services' => $svcLines, 'products' => $products, 'fee' => $fee,
            'appointment_fee' => $apptFee, 'products_total' => self::money($prodTotal), 'gross' => $gross,
            'coupon_discount' => self::money($coupon), 'manual_discount' => self::money($manual),
            'discount' => self::money($coupon + $manual), 'final' => $final, 'paid' => self::money($paid),
            'remaining' => self::money(max(0, $final - $paid)), 'bill' => $bill);
    }

    /** Keep the stored bill total and the appointment's payment label in step. */
    private static function syncAppointment($apptId)
    {
        $appt = Rpc::requireRow('appointments', $apptId, self::$user);
        $b = self::appointmentBill($appt);
        if ($b['bill'] !== null) {
            Db::run('UPDATE billing SET subtotal = ?, discount = ? WHERE id = ?', array($b['gross'], $b['discount'], $b['bill']['id']));
            self::refreshBill($b['bill']['id'], $b['final']);
            $label = self::label(self::statusFor($b['final'], $b['paid']));
        } else {
            $label = 'Unpaid';
        }
        if ((int) $appt['billing_status_manual'] === 1 && $b['bill'] === null) {
            return;
        }
        Db::run('UPDATE appointments SET billing_status = ?, billing_status_manual = 0 WHERE id = ? AND clinic_id = ?',
            array($label, $apptId, self::$cid));
    }

    private static function setPaymentStatus($apptId, $status)
    {
        $appt = self::requireAppointment($apptId);
        if (!in_array($status, array('Paid', 'Unpaid', 'Partially Paid'), true)) {
            throw new RpcError('Unknown payment status.');
        }
        $bill = self::appointmentBillRow($appt['id']);
        if ($bill !== null && (float) $bill['amount_paid'] > 0) {
            throw new RpcError('Payments are recorded for this appointment. Use Pay Remaining instead of changing the status by hand.');
        }
        Db::run('UPDATE appointments SET billing_status = ?, billing_status_manual = 1 WHERE id = ? AND clinic_id = ?',
            array($status, $appt['id'], self::$cid));
        return array('success' => true, 'message' => 'Payment status updated');
    }

    private static function prediscount($channel, array $p)
    {
        $appt = self::requireAppointment($p);
        if ($channel === 'save-appointment-prediscount' || $channel === 'remove-appointment-prediscount') {
            self::assertUnpaid($appt['id']);
            $type = strtoupper((string) self::pick($p, array('discountType'))) === 'PERCENT' ? 'PERCENT' : 'FIXED';
            $value = $channel === 'remove-appointment-prediscount' ? 0 : (float) self::pick($p, array('discountValue'));
            if ($type === 'PERCENT' && $value > 100) {
                throw new RpcError('A percentage discount cannot be more than 100%.');
            }
            Db::run('UPDATE appointments SET prediscount_type = ?, prediscount_value = ? WHERE id = ? AND clinic_id = ?',
                array($value > 0 ? $type : null, $value, $appt['id'], self::$cid));
            self::syncAppointment($appt['id']);
            $appt = self::requireAppointment($appt['id']);
        }
        $bill = self::appointmentBill($appt);
        $existing = !empty($appt['prediscount_type']) && (float) $appt['prediscount_value'] > 0
            ? array('discount_type' => strtolower($appt['prediscount_type']) === 'percent' ? 'percent' : 'fixed',
                'discount_value' => (float) $appt['prediscount_value'])
            : null;
        return array('success' => true, 'message' => $existing ? 'Discount saved' : 'Discount removed',
            'rawTotal' => $bill['gross'], 'existingDiscount' => $existing,
            'discountAmount' => $bill['manual_discount'], 'finalTotal' => $bill['final']);
    }

    private static function paymentDetails($apptId)
    {
        $appt = self::requireAppointment($apptId);
        $b = self::appointmentBill($appt);
        $tx = $b['bill'] !== null ? self::payments($b['bill']['id']) : array();
        return array('success' => true, 'totalDue' => $b['final'], 'totalPaid' => $b['paid'], 'remaining' => $b['remaining'],
            'transactions' => $tx, 'billing_id' => $b['bill'] !== null ? (int) $b['bill']['id'] : null);
    }

    private static function recordAppointmentPayment(array $p)
    {
        $appt = self::requireAppointment($p);
        $amount = (float) self::pick($p, array('amount'));
        $mode = (string) (self::pick($p, array('paymentMode', 'payment_mode')) ?: 'Cash');
        $remainingOnly = !empty($p['payRemainingOnly']);
        $result = self::transaction(function () use ($appt, $p, $amount, $mode, $remainingOnly) {
            $bill = self::appointmentBillRow($appt['id']);
            if (!$remainingOnly && $bill === null) {
                // Products picked in the payment window join the appointment.
                $cart = isset($p['products']['cart']) && is_array($p['products']['cart']) ? $p['products']['cart'] : array();
                foreach ($cart as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $qty = (float) self::pick($item, array('cartQty', 'quantity'));
                    if ($qty <= 0) {
                        continue;
                    }
                    $apId = self::pick($item, array('appointmentProductId'));
                    if ($apId) {
                        $row = Rpc::requireRow('appointment_products', $apId, self::$user);
                        Db::run('UPDATE appointment_products SET quantity = ?, total = ? WHERE id = ?',
                            array($qty, self::money($qty * (float) $row['price']), $row['id']));
                    } else {
                        $pr = self::product(self::pick($item, array('id', 'product_id')));
                        Db::insert('appointment_products', array('clinic_id' => self::$cid, 'appointment_id' => $appt['id'],
                            'product_id' => $pr['id'], 'quantity' => $qty, 'price' => (float) $pr['price'],
                            'total' => self::money($qty * (float) $pr['price']), 'locked' => 0, 'created_at' => self::now()));
                    }
                }
            }
            $calc = self::appointmentBill($appt);
            $coupon = null;
            if ($bill === null) {
                $couponAmt = 0.0;
                $manual = 0.0;
                $code = $remainingOnly ? null : self::pick($p, array('couponCode'));
                if ($code) {
                    $coupon = self::coupon($code);
                    $couponAmt = self::couponAmount($coupon, $calc['appointment_fee']);
                }
                $pct = (float) self::pick($p, array('manualDiscountPercent'));
                $fixed = (float) self::pick($p, array('manualDiscountFixed'));
                $base = max(0, $calc['appointment_fee'] - $couponAmt);
                if ($pct > 0) {
                    $range = array((float) Rpc::setting(self::$user, 'discount_min', '0'), (float) Rpc::setting(self::$user, 'discount_max', '50'));
                    if ($pct > max($range[1], 0)) {
                        throw new RpcError('The discount is above the allowed range ('.$range[1].'%).');
                    }
                    $manual = round($base * $pct / 100);
                } elseif ($fixed > 0) {
                    $manual = min($base, $fixed);
                } elseif (!$code) {
                    $manual = $calc['manual_discount'];
                }
                // Discounts typed for the products in the payment window.
                if (isset($p['products']) && is_array($p['products'])) {
                    $manual += max(0, (float) self::pick($p['products'], array('discount'))) + max(0, (float) self::pick($p['products'], array('manualDiscountAmount')));
                }
                $manual = min($manual, max(0, $calc['gross'] - $couponAmt));
                $client = Db::one('SELECT * FROM clients WHERE id = ?', array($appt['client_id']));
                $pet = Db::one('SELECT pet_name FROM pets WHERE id = ?', array($appt['pet_id']));
                $billId = self::createBill(array('bill_type' => 'APPOINTMENT', 'appointment_id' => $appt['id'],
                    'client_id' => $appt['client_id'], 'customer_name' => $client ? $client['client_name'] : null,
                    'customer_phone' => $client ? $client['contact_number'] : null, 'pet_name' => $pet ? $pet['pet_name'] : null,
                    'subtotal' => $calc['gross'], 'coupon_discount' => $couponAmt, 'manual_discount' => $manual,
                    'discount' => self::money($couponAmt + $manual), 'final_total' => self::money(max(0, $calc['gross'] - $couponAmt - $manual)),
                    'coupon_code' => $coupon ? $coupon['code'] : null, 'payment_mode' => self::modeForDb($mode)));
                self::useCoupon($coupon);
            } else {
                $billId = (int) $bill['id'];
            }
            // Products leave the shelf when they are paid for.
            foreach (Db::all('SELECT * FROM appointment_products WHERE appointment_id = ? AND clinic_id = ? AND COALESCE(locked, 0) = 0',
                array($appt['id'], self::$cid)) as $ap) {
                self::takeStock($ap['product_id'], $ap['quantity']);
                Db::run('UPDATE appointment_products SET locked = 1 WHERE id = ?', array($ap['id']));
            }
            self::syncAppointment($appt['id']);
            $calc = self::appointmentBill($appt);
            if ($amount > $calc['remaining'] + 0.5) {
                throw new RpcError('The amount is more than what is due (Rs '.number_format($calc['remaining']).').');
            }
            self::addPayment($billId, min($amount, $calc['remaining']), $mode);
            self::syncAppointment($appt['id']);
            return $billId;
        });
        $appt = self::requireAppointment($appt['id']);
        $calc = self::appointmentBill($appt);
        $pdf = self::appointmentInvoicePdf($appt, $calc);
        $status = self::label(self::statusFor($calc['final'], $calc['paid']));
        return array('success' => true, 'status' => $status, 'billing_id' => $result, 'pdfPath' => $pdf,
            'message' => $status === 'Paid' ? 'Payment completed successfully!' : 'Partial payment recorded.',
            'remaining' => $calc['remaining']);
    }

    private static function reprintAppointmentInvoice($apptId)
    {
        $appt = self::requireAppointment($apptId);
        $calc = self::appointmentBill($appt);
        if ($calc['bill'] === null) {
            throw new RpcError('No payment has been recorded for this appointment yet.');
        }
        return array('success' => true, 'billing_id' => (int) $calc['bill']['id'], 'line_items' => $calc['lines'],
            'subtotal' => $calc['gross'], 'coupon_discount' => $calc['coupon_discount'], 'manual_discount' => $calc['manual_discount'],
            'final_total' => $calc['final'], 'coupon' => $calc['bill']['coupon_code'], 'pdfPath' => self::appointmentInvoicePdf($appt, $calc));
    }

    /** Appointments still owed, oldest first, optionally for one client. */
    private static function owedAppointments($clientId = null)
    {
        $sql = "SELECT * FROM appointments WHERE clinic_id = ? AND COALESCE(billing_status, 'Unpaid') <> 'Paid'
                AND UPPER(COALESCE(status, '')) <> 'CANCELLED' AND appointment_date <= ?";
        $params = array(self::$cid, date('Y-m-d'));
        if ($clientId !== null) {
            $sql .= ' AND client_id = ?';
            $params[] = $clientId;
        }
        $out = array();
        foreach (Db::all($sql.' ORDER BY appointment_date, id', $params) as $a) {
            $calc = self::appointmentBill($a);
            if ($calc['remaining'] > 0.004) {
                $out[] = array($a, $calc);
            }
        }
        return $out;
    }

    private static function payAllAppointments(array $p)
    {
        $client = Rpc::requireRow('clients', self::pick($p, array('client_id')), self::$user);
        $mode = (string) (self::pick($p, array('payment_mode')) ?: 'Cash');
        $count = 0;
        $total = 0.0;
        foreach (self::owedAppointments($client['id']) as $pair) {
            $r = self::recordAppointmentPayment(array('appointmentId' => $pair[0]['id'], 'amount' => $pair[1]['remaining'],
                'paymentMode' => $mode, 'payRemainingOnly' => $pair[1]['bill'] !== null));
            $count++;
            $total += $pair[1]['remaining'];
        }
        return array('success' => true, 'appointmentCount' => $count, 'totalPaid' => self::money($total));
    }

    // =================================================================== payments screen

    private static function paymentsList(array $p)
    {
        list($page, $limit) = Rpc::paging($p);
        $where = array('a.clinic_id = :cid', "(b.id IS NOT NULL OR a.appointment_date <= :today)");
        $params = array('cid' => self::$cid, 'today' => date('Y-m-d'));
        $st = isset($p['statusFilter']) ? (string) $p['statusFilter'] : 'all';
        if ($st !== '' && strtolower($st) !== 'all') {
            $where[] = "LOWER(COALESCE(a.billing_status, 'Unpaid')) = LOWER(:st)";
            $params['st'] = $st;
        }
        if (!empty($p['search']) && is_string($p['search'])) {
            $where[] = '(c.client_name LIKE :q1 OR c.contact_number LIKE :q2 OR pt.pet_name LIKE :q3)';
            $params['q1'] = $params['q2'] = $params['q3'] = '%'.trim($p['search']).'%';
        }
        $from = "FROM appointments a LEFT JOIN clients c ON c.id = a.client_id LEFT JOIN pets pt ON pt.id = a.pet_id
            LEFT JOIN billing b ON b.appointment_id = a.id AND b.clinic_id = a.clinic_id AND b.bill_type = 'APPOINTMENT'
            WHERE ".implode(' AND ', $where);
        $total = (int) Db::one('SELECT COUNT(*) AS n '.$from, $params)['n'];
        $rows = Db::all('SELECT a.* '.$from.' ORDER BY a.appointment_date DESC, a.id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params);
        $rows = Rpc::enrich($rows, 'appointment_id');
        foreach ($rows as &$r) {
            $calc = self::appointmentBill($r);
            $r['total_due'] = $calc['final'];
            $r['total_paid'] = $calc['paid'];
            $r['billing_status'] = $r['billing_status'] ?: 'Unpaid';
            $r['billing_id'] = $calc['bill'] !== null ? (int) $calc['bill']['id'] : null;
            $r['payment_summary'] = $calc['bill'] !== null ? self::paymentSummary($calc['bill']['id']) : '';
            $r['appointment_fee'] = $calc['appointment_fee'];
            $r['products_total'] = $calc['products_total'];
            $r['discount_amount'] = $calc['discount'];
            $r['final_amount'] = $calc['final'];
        }
        unset($r);
        return array('success' => true, 'payments' => $rows, 'data' => $rows, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function matchesSearch(array $client, $search)
    {
        $search = strtolower(trim((string) $search));
        return $search === '' || strpos(strtolower((string) $client['client_name']), $search) !== false
            || strpos(strtolower((string) $client['contact_number']), $search) !== false;
    }

    private static function pageOf(array $rows, array $p)
    {
        list($page, $limit) = Rpc::paging($p);
        $total = count($rows);
        return array('rows' => array_values(array_slice($rows, ($page - 1) * $limit, $limit)), 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function unpaidAppointmentClients(array $p)
    {
        $clients = array();
        foreach (self::owedAppointments() as $pair) {
            list($a, $calc) = $pair;
            if (!isset($clients[$a['client_id']])) {
                $c = Db::one('SELECT * FROM clients WHERE id = ?', array($a['client_id']));
                if ($c === null || !self::matchesSearch($c, isset($p['search']) ? $p['search'] : '')) {
                    $clients[$a['client_id']] = false;
                    continue;
                }
                $clients[$a['client_id']] = array('client_id' => (int) $c['id'], 'client_name' => $c['client_name'],
                    'contact_number' => $c['contact_number'], 'address' => $c['address'], 'branch_id' => null,
                    'unpaid_count' => 0, 'total_due' => 0.0, 'appointments' => array());
            }
            if ($clients[$a['client_id']] === false) {
                continue;
            }
            $pet = Db::one('SELECT pet_name FROM pets WHERE id = ?', array($a['pet_id']));
            $clients[$a['client_id']]['unpaid_count']++;
            $clients[$a['client_id']]['total_due'] = self::money($clients[$a['client_id']]['total_due'] + $calc['remaining']);
            $clients[$a['client_id']]['appointments'][] = array(
                'appointment_id' => (int) $a['id'], 'date' => $a['appointment_date'], 'time' => $a['appointment_time'],
                'pet_name' => $pet ? $pet['pet_name'] : null, 'billing_status' => $a['billing_status'] ?: 'Unpaid',
                'amount' => $calc['final'], 'remaining' => $calc['remaining'], 'appointment_fee' => $calc['appointment_fee'],
                'first_time_fee' => $calc['fee'], 'services' => $calc['services'], 'products' => $calc['products'],
                'products_total' => $calc['products_total'], 'discount_amount' => $calc['discount'],
            );
        }
        $rows = array_values(array_filter($clients));
        usort($rows, function ($x, $y) { return strcasecmp($x['client_name'], $y['client_name']); });
        $pg = self::pageOf($rows, $p);
        return array('success' => true, 'clients' => $pg['rows'], 'data' => $pg['rows'], 'total' => $pg['total'],
            'page' => $pg['page'], 'totalPages' => $pg['totalPages']);
    }

    private static function owedBills($type, $clientId = null)
    {
        $sql = 'SELECT * FROM billing WHERE clinic_id = ? AND bill_type = ? AND client_id IS NOT NULL AND final_total - amount_paid > 0.004';
        $params = array(self::$cid, $type);
        if ($clientId !== null) {
            $sql .= ' AND client_id = ?';
            $params[] = $clientId;
        }
        return Db::all($sql.' ORDER BY id', $params);
    }

    private static function unpaidBillClients($type, array $p)
    {
        $clients = array();
        foreach (self::owedBills($type) as $b) {
            if (!isset($clients[$b['client_id']])) {
                $c = Db::one('SELECT * FROM clients WHERE id = ? AND clinic_id = ?', array($b['client_id'], self::$cid));
                if ($c === null || !self::matchesSearch($c, isset($p['search']) ? $p['search'] : '')) {
                    $clients[$b['client_id']] = false;
                    continue;
                }
                $clients[$b['client_id']] = array('client_id' => (int) $c['id'], 'client_name' => $c['client_name'],
                    'contact_number' => $c['contact_number'], 'address' => $c['address'], 'unpaid_count' => 0, 'total_due' => 0.0);
            }
            if ($clients[$b['client_id']] === false) {
                continue;
            }
            $clients[$b['client_id']]['unpaid_count']++;
            $clients[$b['client_id']]['total_due'] = self::money($clients[$b['client_id']]['total_due'] + (float) $b['final_total'] - (float) $b['amount_paid']);
        }
        $rows = array_values(array_filter($clients));
        $pg = self::pageOf($rows, $p);
        return array('success' => true, 'clients' => $pg['rows'], 'data' => $pg['rows'], 'total' => $pg['total'],
            'page' => $pg['page'], 'totalPages' => $pg['totalPages']);
    }

    private static function unpaidBills($type, $clientId)
    {
        if (is_array($clientId)) {
            $clientId = self::pick($clientId, array('client_id', 'clientId', 'id'));
        }
        $out = array();
        foreach (self::owedBills($type, $clientId) as $b) {
            $items = self::billItems($b['id']);
            $out[] = array('id' => (int) $b['id'], 'billing_id' => (int) $b['id'], 'invoice_no' => $b['invoice_no'],
                'date' => $b['created_at'], 'total' => (float) $b['final_total'], 'final_amount' => (float) $b['final_total'],
                'paid' => (float) $b['amount_paid'], 'remaining' => self::money((float) $b['final_total'] - (float) $b['amount_paid']),
                'items' => $items);
        }
        return $out;
    }

    private static function payAllBills($type, array $p)
    {
        $client = Rpc::requireRow('clients', self::pick($p, array('client_id')), self::$user);
        $mode = (string) (self::pick($p, array('payment_mode')) ?: 'Cash');
        return self::transaction(function () use ($type, $client, $mode) {
            $count = 0;
            $total = 0.0;
            foreach (self::owedBills($type, $client['id']) as $b) {
                $due = self::money((float) $b['final_total'] - (float) $b['amount_paid']);
                self::addPayment($b['id'], $due, $mode);
                $count++;
                $total += $due;
            }
            return array($count, self::money($total));
        });
    }

    private static function completePayment(array $p, $previewOnly)
    {
        $cart = isset($p['cart']) && is_array($p['cart']) ? $p['cart'] : array();
        if ($cart === array()) {
            throw new RpcError('The cart is empty.');
        }
        $lines = array();
        $subtotal = 0.0;
        foreach ($cart as $item) {
            $qty = (float) self::pick($item, array('cartQty', 'quantity'));
            if ($qty <= 0) {
                throw new RpcError('Every item needs a quantity above 0.');
            }
            $pr = self::product(self::pick($item, array('id', 'product_id')));
            $price = (float) $pr['price'];
            $lines[] = array('product_id' => $pr['id'], 'name' => $pr['name'], 'quantity' => $qty, 'price' => $price,
                'total' => self::money($qty * $price));
            $subtotal += $qty * $price;
        }
        $subtotal = self::money($subtotal);
        $coupon = !empty($p['coupon']) ? self::coupon($p['coupon']) : null;
        $couponAmt = self::couponAmount($coupon, $subtotal);
        $manual = min(max(0, (float) self::pick($p, array('manualDiscountAmount'))), max(0, $subtotal - $couponAmt));
        $final = self::money(max(0, $subtotal - $couponAmt - $manual));
        $customer = array('client_name' => self::pick($p, array('customerName')), 'contact_number' => self::pick($p, array('customerPhone')));
        if ($previewOnly) {
            $pdf = self::invoicePdf('Invoice (preview)', null, $customer, $lines, $subtotal, $couponAmt, $manual, $final, 0, $coupon ? $coupon['code'] : null);
            return array('success' => true, 'pdfPath' => self::saveFile($pdf, 'pdf'));
        }
        $clientId = self::pick($p, array('client_id'));
        if ($clientId) {
            Rpc::requireRow('clients', $clientId, self::$user);
        }
        $methods = isset($p['paymentMethods']) && is_array($p['paymentMethods']) ? $p['paymentMethods'] : array();
        $paid = 0.0;
        foreach ($methods as $m) {
            $paid += max(0, (float) self::pick($m, array('amount')));
        }
        if ($paid > $final + 0.5) {
            throw new RpcError('The payments add up to more than the total.');
        }
        if ($paid + 0.5 < $final && !$clientId) {
            throw new RpcError('To leave part of the bill unpaid, pick a registered client first.');
        }
        $billId = self::transaction(function () use ($lines, $subtotal, $coupon, $couponAmt, $manual, $final, $customer, $clientId, $methods) {
            $mode = isset($methods[0]['method']) ? $methods[0]['method'] : 'Cash';
            $billId = self::createBill(array('bill_type' => 'POS', 'client_id' => $clientId ?: null,
                'customer_name' => $customer['client_name'], 'customer_phone' => $customer['contact_number'],
                'subtotal' => $subtotal, 'coupon_discount' => $couponAmt, 'manual_discount' => $manual,
                'discount' => self::money($couponAmt + $manual), 'final_total' => $final,
                'coupon_code' => $coupon ? $coupon['code'] : null, 'payment_mode' => self::modeForDb($mode)));
            foreach ($lines as $l) {
                self::takeStock($l['product_id'], $l['quantity']);
                self::addItem($billId, $l['name'], $l['quantity'], $l['price'], $l['product_id']);
            }
            foreach ($methods as $m) {
                $amt = (float) self::pick($m, array('amount'));
                if ($amt > 0) {
                    self::addPayment($billId, $amt, self::pick($m, array('method')));
                }
            }
            self::refreshBill($billId);
            self::useCoupon($coupon);
            return $billId;
        });
        $bill = self::bill($billId);
        $pdf = self::invoicePdf('Invoice '.$bill['invoice_no'], $bill, $customer, $lines, $subtotal, $couponAmt, $manual, $final,
            (float) $bill['amount_paid'], $coupon ? $coupon['code'] : null);
        return array('success' => true, 'message' => 'Payment saved. Invoice '.$bill['invoice_no'].'.', 'billing_id' => $billId,
            'invoice_no' => $bill['invoice_no'], 'pdfPath' => self::saveFile($pdf, 'pdf'));
    }

    /** Create or edit a quick bill (free-text lines, products take stock). */
    private static function saveQuickBill(array $p, $editId)
    {
        $items = isset($p['line_items']) && is_array($p['line_items']) ? $p['line_items'] : array();
        $lines = array();
        $subtotal = 0.0;
        foreach ($items as $it) {
            $name = trim((string) self::pick($it, array('name')));
            $qty = (float) self::pick($it, array('quantity'));
            $price = (float) self::pick($it, array('price'));
            if ($name === '' || $qty <= 0 || $price < 0) {
                continue;
            }
            $pid = self::pick($it, array('product_id'));
            if ($pid) {
                self::product($pid);
            }
            $lines[] = array('name' => $name, 'quantity' => $qty, 'price' => $price, 'product_id' => $pid ?: null, 'total' => self::money($qty * $price));
            $subtotal += $qty * $price;
        }
        if ($lines === array()) {
            throw new RpcError('Add at least one line with a description and a price.');
        }
        $subtotal = self::money($subtotal);
        $code = self::pick($p, array('couponCode'));
        $coupon = $code ? self::coupon($code) : null;
        $couponAmt = self::couponAmount($coupon, $subtotal);
        $manual = min(max(0, (float) self::pick($p, array('manualDiscountAmount'))), max(0, $subtotal - $couponAmt));
        $final = self::money(max(0, $subtotal - $couponAmt - $manual));
        $mode = self::pick($p, array('paymentMode'));
        $amount = $mode ? min($final, max(0, (float) self::pick($p, array('amount')))) : 0.0;
        $customer = isset($p['customer']) && is_array($p['customer']) ? $p['customer'] : array();
        $clientId = self::pick($p, array('client_id'));
        if ($clientId) {
            Rpc::requireRow('clients', $clientId, self::$user);
        }
        if ($amount + 0.5 < $final && !$clientId) {
            throw new RpcError('To leave part of the bill unpaid, pick a registered client first.');
        }
        $billId = self::transaction(function () use ($editId, $lines, $subtotal, $coupon, $couponAmt, $manual, $final, $customer, $clientId, $mode, $amount) {
            $data = array('bill_type' => 'QUICK', 'client_id' => $clientId ?: null,
                'customer_name' => self::pick($customer, array('client_name')), 'customer_phone' => self::pick($customer, array('contact_number')),
                'pet_name' => self::pick($customer, array('pet_name')), 'subtotal' => $subtotal, 'coupon_discount' => $couponAmt,
                'manual_discount' => $manual, 'discount' => self::money($couponAmt + $manual), 'final_total' => $final,
                'coupon_code' => $coupon ? $coupon['code'] : null);
            if ($editId) {
                $old = self::bill($editId);
                if ($old['bill_type'] !== 'QUICK') {
                    throw new RpcError('Bill not found.');
                }
                foreach (self::billItems($old['id']) as $it) {
                    self::returnStock($it['product_id'], $it['quantity']);
                }
                Db::delete('billing_items', 'billing_id = :b AND clinic_id = :c', array('b' => $old['id'], 'c' => self::$cid));
                Db::delete('pv_payments', 'billing_id = :b AND clinic_id = :c', array('b' => $old['id'], 'c' => self::$cid));
                Db::update('billing', $data, 'id = :id AND clinic_id = :cid', array('id' => $old['id'], 'cid' => self::$cid));
                $billId = (int) $old['id'];
            } else {
                $billId = self::createBill($data);
                self::useCoupon($coupon);
            }
            foreach ($lines as $l) {
                if ($l['product_id']) {
                    self::takeStock($l['product_id'], $l['quantity']);
                }
                self::addItem($billId, $l['name'], $l['quantity'], $l['price'], $l['product_id'], $l['product_id'] ? 'product' : 'service');
            }
            if ($amount > 0) {
                self::addPayment($billId, $amount, $mode);
            }
            self::refreshBill($billId, $final);
            return $billId;
        });
        $bill = self::bill($billId);
        $pdf = self::invoicePdf('Invoice '.$bill['invoice_no'], $bill, $customer, $lines, $subtotal, $couponAmt, $manual, $final,
            (float) $bill['amount_paid'], $coupon ? $coupon['code'] : null);
        return array('success' => true, 'message' => $editId ? 'Quick bill updated' : 'Quick bill saved', 'billing_id' => $billId,
            'id' => $billId, 'invoice_no' => $bill['invoice_no'], 'finalTotal' => $final, 'amountPaid' => (float) $bill['amount_paid'],
            'data' => array('__pdfBuffer' => base64_encode($pdf)));
    }

    private static function quickBills(array $p)
    {
        list($page, $limit) = Rpc::paging($p);
        $where = "clinic_id = :cid AND bill_type = 'QUICK'";
        $params = array('cid' => self::$cid);
        if (!empty($p['search']) && is_string($p['search'])) {
            $where .= ' AND (customer_name LIKE :q1 OR customer_phone LIKE :q2 OR invoice_no LIKE :q3 OR pet_name LIKE :q4)';
            $params['q1'] = $params['q2'] = $params['q3'] = $params['q4'] = '%'.trim($p['search']).'%';
        }
        $total = (int) Db::one('SELECT COUNT(*) AS n FROM billing WHERE '.$where, $params)['n'];
        $rows = Db::all('SELECT * FROM billing WHERE '.$where.' ORDER BY id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params);
        foreach ($rows as &$r) {
            $r['items'] = self::billItems($r['id']);
            $r['total'] = (float) $r['final_total'];
            $r['discount_amount'] = (float) $r['discount'];
            $r['status'] = self::label($r['status']);
            $r['payment_mode'] = (float) $r['amount_paid'] > 0 ? $r['payment_mode'] : null;
        }
        unset($r);
        return array('success' => true, 'quickBills' => $rows, 'data' => $rows, 'total' => $total, 'page' => $page,
            'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    /** Product sales from the shop, quick bills and appointments, newest first. */
    private static function productTransactions(array $p)
    {
        $rows = array();
        foreach (Db::all("SELECT i.*, b.created_at AS billing_date, b.customer_name, b.customer_phone
                FROM billing_items i JOIN billing b ON b.id = i.billing_id
                WHERE i.clinic_id = ? AND i.product_id IS NOT NULL", array(self::$cid)) as $r) {
            $rows[] = array('item_id' => (string) $r['id'], 'billing_id' => (int) $r['billing_id'], 'billing_date' => $r['billing_date'],
                'customer_name' => $r['customer_name'], 'customer_phone' => $r['customer_phone'], 'product_id' => (int) $r['product_id'],
                'product_name' => $r['name'], 'quantity' => (float) $r['quantity'], 'price' => (float) $r['price'],
                'total' => (float) $r['total'], 'linked_appointment_count' => 0);
        }
        foreach (Db::all("SELECT ap.*, pr.name AS product_name, b.id AS bill_id, b.created_at AS billing_date, c.client_name, c.contact_number
                FROM appointment_products ap JOIN appointments a ON a.id = ap.appointment_id
                LEFT JOIN products pr ON pr.id = ap.product_id LEFT JOIN clients c ON c.id = a.client_id
                LEFT JOIN billing b ON b.appointment_id = a.id AND b.bill_type = 'APPOINTMENT' AND b.clinic_id = a.clinic_id
                WHERE ap.clinic_id = ? AND ap.locked = 1", array(self::$cid)) as $r) {
            $rows[] = array('item_id' => 'ap-'.$r['id'], 'billing_id' => $r['bill_id'] ? (int) $r['bill_id'] : null,
                'billing_date' => $r['created_at'] ?: $r['billing_date'], 'customer_name' => $r['client_name'],
                'customer_phone' => $r['contact_number'], 'product_id' => (int) $r['product_id'], 'product_name' => $r['product_name'],
                'quantity' => (float) $r['quantity'], 'price' => (float) $r['price'], 'total' => (float) $r['total'],
                'linked_appointment_count' => 1, 'appointment_id' => (int) $r['appointment_id']);
        }
        $q = strtolower(trim(isset($p['search']) ? (string) $p['search'] : ''));
        if ($q !== '') {
            $rows = array_values(array_filter($rows, function ($r) use ($q) {
                return strpos(strtolower($r['product_name'].' '.$r['customer_name'].' '.$r['customer_phone'].' #'.$r['billing_id']), $q) !== false;
            }));
        }
        usort($rows, function ($x, $y) { return strcmp((string) $y['billing_date'], (string) $x['billing_date']); });
        $pg = self::pageOf($rows, $p);
        return array('success' => true, 'transactions' => $pg['rows'], 'data' => $pg['rows'], 'total' => $pg['total'],
            'page' => $pg['page'], 'totalPages' => $pg['totalPages']);
    }

    /** Take a sold product back: stock returns and the bill shrinks. */
    private static function returnProduct(array $p)
    {
        $itemId = (string) self::pick($p, array('item_id'));
        $qty = (float) self::pick($p, array('return_qty'));
        if ($qty <= 0) {
            throw new RpcError('Enter how many units are coming back.');
        }
        self::transaction(function () use ($itemId, $qty) {
            if (strpos($itemId, 'ap-') === 0) {
                $row = Rpc::requireRow('appointment_products', (int) substr($itemId, 3), self::$user);
                $qty = min($qty, (float) $row['quantity']);
                self::returnStock($row['product_id'], $qty);
                $left = (float) $row['quantity'] - $qty;
                if ($left <= 0.0001) {
                    Db::delete('appointment_products', 'id = :id', array('id' => $row['id']));
                } else {
                    Db::run('UPDATE appointment_products SET quantity = ?, total = ? WHERE id = ?', array($left, self::money($left * (float) $row['price']), $row['id']));
                }
                self::syncAppointment($row['appointment_id']);
                return;
            }
            $row = Rpc::requireRow('billing_items', (int) $itemId, self::$user);
            $qty = min($qty, (float) $row['quantity']);
            self::returnStock($row['product_id'], $qty);
            $left = (float) $row['quantity'] - $qty;
            if ($left <= 0.0001) {
                Db::delete('billing_items', 'id = :id', array('id' => $row['id']));
            } else {
                Db::run('UPDATE billing_items SET quantity = ?, total = ? WHERE id = ?', array($left, self::money($left * (float) $row['price']), $row['id']));
            }
            $bill = self::bill($row['billing_id']);
            $sub = (float) Db::one('SELECT COALESCE(SUM(total), 0) AS s FROM billing_items WHERE billing_id = ?', array($bill['id']))['s'];
            $disc = min((float) $bill['discount'], $sub);
            Db::run('UPDATE billing SET subtotal = ?, discount = ? WHERE id = ?', array(self::money($sub), self::money($disc), $bill['id']));
            self::refreshBill($bill['id'], max(0, $sub - $disc));
        });
        return array('success' => true, 'message' => 'Stock restored');
    }

    private static function deleteTransaction(array $p)
    {
        $id = self::pick($p, array('id'));
        $type = (string) self::pick($p, array('type'));
        if ($type === 'Expense') {
            Rpc::requireRow('expenses', $id, self::$user);
            Db::delete('expenses', 'id = :id AND clinic_id = :c', array('id' => $id, 'c' => self::$cid));
            return array('success' => true, 'message' => 'Expense deleted');
        }
        self::deleteBill($id);
        return array('success' => true, 'message' => 'Transaction deleted');
    }

    private static function expensesList(array $p)
    {
        list($page, $limit) = Rpc::paging($p);
        $where = 'e.clinic_id = :cid';
        $params = array('cid' => self::$cid);
        $cat = isset($p['category']) ? trim((string) $p['category']) : '';
        if ($cat !== '' && strtolower($cat) !== 'all' && strpos(strtolower($cat), 'all ') !== 0) {
            $where .= ctype_digit($cat) ? ' AND e.category_id = :cat' : ' AND ec.name = :cat';
            $params['cat'] = $cat;
        }
        if (!empty($p['search']) && is_string($p['search'])) {
            $where .= ' AND (e.name LIKE :q1 OR e.notes LIKE :q2)';
            $params['q1'] = $params['q2'] = '%'.trim($p['search']).'%';
        }
        $from = 'FROM expenses e LEFT JOIN expense_categories ec ON ec.id = e.category_id WHERE '.$where;
        $total = (int) Db::one('SELECT COUNT(*) AS n '.$from, $params)['n'];
        $rows = Db::all('SELECT e.*, ec.name AS category_name '.$from.' ORDER BY COALESCE(e.date, e.created_at) DESC, e.id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params);
        foreach ($rows as &$r) {
            $r['date'] = $r['date'] ?: substr((string) $r['created_at'], 0, 10);
            $r['expense_id'] = $r['id'];
        }
        unset($r);
        $cats = Db::all('SELECT id, name FROM expense_categories WHERE clinic_id = ? ORDER BY name', array(self::$cid));
        return array('success' => true, 'expenses' => $rows, 'data' => $rows, 'categories' => $cats, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    // =================================================================== boarding

    private static function requireStay($id)
    {
        return Rpc::requireRow('boarding_stays', $id, self::$user);
    }

    private static function addCageType(array $p)
    {
        $free = !empty($p['is_free_area']);
        $name = trim((string) self::pick($p, array('type_name')));
        $qty = $free ? 1 : (int) self::pick($p, array('quantity'));
        if (!$free && ($name === '' || $qty < 1)) {
            throw new RpcError('Type name and quantity are required.');
        }
        if ($qty > 200) {
            throw new RpcError('Add at most 200 cages at a time.');
        }
        $id = self::transaction(function () use ($free, $name, $qty) {
            $id = Db::insert('cage_types', array('clinic_id' => self::$cid, 'type_name' => $name !== '' ? $name : 'Free area',
                'is_free_area' => $free ? 1 : 0, 'quantity' => $qty, 'created_at' => self::now()));
            self::makeUnits($id, $free ? 'Free area' : $name, 1, $qty);
            return $id;
        });
        return array('success' => true, 'id' => $id, 'message' => 'Cage type added');
    }

    private static function makeUnits($typeId, $name, $from, $to)
    {
        for ($i = $from; $i <= $to; $i++) {
            Db::insert('cage_units', array('clinic_id' => self::$cid, 'cage_type_id' => $typeId, 'unit_label' => $name.' '.$i, 'is_active' => 1));
        }
    }

    private static function updateCageType(array $p)
    {
        $type = Rpc::requireRow('cage_types', self::pick($p, array('id', 'cage_type_id')), self::$user);
        $name = trim((string) self::pick($p, array('type_name')));
        $qty = self::pick($p, array('quantity'));
        self::transaction(function () use ($type, $name, $qty) {
            if ($name !== '') {
                Db::run('UPDATE cage_types SET type_name = ? WHERE id = ?', array($name, $type['id']));
            }
            if ($qty !== null && !(int) $type['is_free_area']) {
                $qty = (int) $qty;
                $units = Db::all('SELECT * FROM cage_units WHERE cage_type_id = ? AND clinic_id = ? AND is_active = 1 ORDER BY id', array($type['id'], self::$cid));
                if ($qty > count($units)) {
                    self::makeUnits($type['id'], $name !== '' ? $name : $type['type_name'], count($units) + 1, $qty);
                } elseif ($qty < count($units)) {
                    // Retire the highest-numbered empty cages only.
                    $drop = count($units) - $qty;
                    foreach (array_reverse($units) as $u) {
                        if ($drop === 0) {
                            break;
                        }
                        if (!Db::one('SELECT id FROM boarding_stays WHERE cage_unit_id = ? AND date_out IS NULL', array($u['id']))) {
                            Db::run('UPDATE cage_units SET is_active = 0 WHERE id = ?', array($u['id']));
                            $drop--;
                        }
                    }
                    if ($drop > 0) {
                        throw new RpcError('Some of those cages are occupied. Check the pets out first.');
                    }
                }
                Db::run('UPDATE cage_types SET quantity = ? WHERE id = ?', array($qty, $type['id']));
            }
        });
        return array('success' => true, 'message' => 'Cage type updated');
    }

    private static function cageUnits($freeOnly)
    {
        $units = Db::all('SELECT u.id, u.cage_type_id, u.unit_label, u.is_active, t.type_name, t.is_free_area,
                s.id AS stay_id, s.pet_id, s.client_id, s.date_in, s.expected_checkout_date, s.requires_monitoring
            FROM cage_units u JOIN cage_types t ON t.id = u.cage_type_id
            LEFT JOIN boarding_stays s ON s.cage_unit_id = u.id AND s.date_out IS NULL AND s.clinic_id = u.clinic_id
            WHERE u.clinic_id = ? AND u.is_active = 1 ORDER BY t.type_name, u.id', array(self::$cid));
        $units = Rpc::enrich($units);
        $out = array();
        $today = date('Y-m-d');
        $seen = array();
        foreach ($units as $u) {
            $u['is_free_area'] = (int) $u['is_free_area'];
            $u['cage_label'] = $u['unit_label'];
            $u['is_occupied'] = $u['stay_id'] !== null;
            $u['status'] = $u['is_occupied'] ? 'occupied' : 'free';
            $u['requires_monitoring'] = (int) $u['requires_monitoring'];
            $u['active_checkout_today'] = $u['expected_checkout_date'] !== null && substr($u['expected_checkout_date'], 0, 10) <= $today;
            if ($freeOnly) {
                // A free area takes any number of pets.
                if ($u['is_occupied'] && !$u['is_free_area']) {
                    continue;
                }
                if (isset($seen[$u['id']])) {
                    continue;
                }
                $seen[$u['id']] = true;
                $u['stay_id'] = null;
            }
            $out[] = $u;
        }
        return $out;
    }

    private static function stays($condition)
    {
        $rows = Db::all('SELECT s.*, u.unit_label, t.type_name, t.is_free_area FROM boarding_stays s
            LEFT JOIN cage_units u ON u.id = s.cage_unit_id LEFT JOIN cage_types t ON t.id = u.cage_type_id
            WHERE s.clinic_id = ? AND '.$condition.' ORDER BY s.id DESC', array(self::$cid));
        $rows = Rpc::enrich($rows, 'stay_id');
        $today = date('Y-m-d');
        foreach ($rows as &$r) {
            $r['cage_label'] = $r['unit_label'];
            $r['requires_monitoring'] = (int) $r['requires_monitoring'];
            $r['active_checkout_today'] = $r['date_out'] === null && $r['expected_checkout_date'] !== null
                && substr($r['expected_checkout_date'], 0, 10) <= $today;
        }
        unset($r);
        return $rows;
    }

    private static function createStay(array $p)
    {
        $pet = Rpc::requireRow('pets', self::pick($p, array('pet_id')), self::$user);
        $unit = Rpc::requireRow('cage_units', self::pick($p, array('cage_unit_id')), self::$user);
        $type = Db::one('SELECT * FROM cage_types WHERE id = ?', array($unit['cage_type_id']));
        if (!($type && (int) $type['is_free_area']) && Db::one('SELECT id FROM boarding_stays WHERE cage_unit_id = ? AND date_out IS NULL AND clinic_id = ?', array($unit['id'], self::$cid))) {
            throw new RpcError('That cage is already taken.');
        }
        if (Db::one('SELECT id FROM boarding_stays WHERE pet_id = ? AND date_out IS NULL AND clinic_id = ?', array($pet['id'], self::$cid))) {
            throw new RpcError($pet['pet_name'].' is already checked in.');
        }
        $settings = Db::one('SELECT * FROM boarding_settings WHERE clinic_id = ? ORDER BY id LIMIT 1', array(self::$cid));
        $row = Rpc::cleanData('boarding_stays', $p);
        unset($row['date_out'], $row['billing_id'], $row['amount_paid'], $row['payment_mode']);
        $row['pet_id'] = $pet['id'];
        $row['client_id'] = $pet['client_id'];
        $row['status'] = 'ACTIVE';
        $row['clinic_id'] = self::$cid;
        $row['created_at'] = self::now();
        if (empty($row['feeding_interval_minutes'])) {
            $row['feeding_interval_minutes'] = $settings ? $settings['feeding_interval_minutes'] : 480;
        }
        if (empty($row['monitoring_interval_minutes'])) {
            $row['monitoring_interval_minutes'] = $settings ? $settings['monitoring_interval_minutes'] : 60;
        }
        if (empty($row['service_id'])) {
            unset($row['service_id']);
        }
        Rpc::checkReferences('boarding_stays', $row, self::$user);
        $id = Db::insert('boarding_stays', $row);
        $stay = self::stays('s.id = '.(int) $id)[0];
        $stay['id'] = $id;
        return array('success' => true, 'stay' => $stay, 'id' => $id, 'message' => 'Checked in');
    }

    private static function careLog($stayId)
    {
        if (is_array($stayId)) {
            $stayId = self::pick($stayId, array('stay_id', 'id'));
        }
        $rows = Db::all('SELECT l.*, m.drug_name FROM boarding_care_log l LEFT JOIN boarding_medications m ON m.id = l.medication_id
            WHERE l.stay_id = ? AND l.clinic_id = ? ORDER BY l.id DESC', array($stayId, self::$cid));
        foreach ($rows as &$r) {
            $r['log_type'] = strtoupper((string) $r['log_type']);
            $r['logged_at'] = $r['created_at'];
            $r['quantity'] = (float) $r['quantity'];
            $r['price'] = $r['price'] === null ? null : (float) $r['price'];
            $r['display_name'] = $r['display_name'] ?: ($r['item_name'] ?: $r['drug_name']);
        }
        unset($r);
        return array('success' => true, 'entries' => $rows, 'log' => $rows, 'data' => $rows);
    }

    private static function logCare($type, array $p)
    {
        $stay = self::requireStay(self::pick($p, array('stay_id')));
        $row = Rpc::cleanData('boarding_care_log', $p);
        $row['stay_id'] = $stay['id'];
        $row['log_type'] = $type;
        $row['clinic_id'] = self::$cid;
        $row['created_at'] = self::now();
        $row['logged_by'] = self::$user['name'];
        if ($type === 'MEDICATION' && !empty($row['medication_id'])) {
            $med = Rpc::requireRow('boarding_medications', $row['medication_id'], self::$user);
            $row += array('display_name' => $med['drug_name']);
            if (empty($row['product_id']) && !empty($med['product_id'])) {
                $row['product_id'] = $med['product_id'];
                $row['quantity'] = isset($row['quantity']) && (float) $row['quantity'] > 0 ? $row['quantity'] : $med['quantity'];
                $row['price'] = isset($row['price']) && $row['price'] !== null ? $row['price'] : $med['price'];
            }
        }
        Rpc::checkReferences('boarding_care_log', $row, self::$user);
        $id = self::transaction(function () use ($row) {
            if (!empty($row['product_id']) && (float) (isset($row['quantity']) ? $row['quantity'] : 0) > 0) {
                $pr = self::takeStock($row['product_id'], $row['quantity']);
                if (!isset($row['price']) || $row['price'] === null || $row['price'] === '') {
                    $row['price'] = (float) $pr['price'];
                }
                if (empty($row['item_name'])) {
                    $row['item_name'] = $pr['name'];
                }
            }
            return Db::insert('boarding_care_log', $row);
        });
        return array('success' => true, 'id' => $id, 'message' => $type === 'FEEDING' ? 'Feeding logged' : 'Medication logged');
    }

    /** Nights stayed and the boarding service rate. */
    private static function stayCharges(array $stay)
    {
        $in = strtotime(substr((string) $stay['date_in'], 0, 10)) ?: time();
        $out = strtotime(substr((string) ($stay['date_out'] ?: date('Y-m-d')), 0, 10)) ?: time();
        $nights = max(1, (int) round(($out - $in) / 86400));
        $svc = $stay['service_id'] ? Db::one('SELECT * FROM services WHERE id = ? AND clinic_id = ?', array($stay['service_id'], self::$cid)) : null;
        $care = Db::all('SELECT log_type, quantity, price FROM boarding_care_log WHERE stay_id = ? AND clinic_id = ?', array($stay['id'], self::$cid));
        $feeding = 0.0;
        $meds = 0.0;
        foreach ($care as $c) {
            $amt = (float) $c['price'] * max(1, (float) $c['quantity']);
            if (strtoupper($c['log_type']) === 'FEEDING') {
                $feeding += $amt;
            } else {
                $meds += $amt;
            }
        }
        return array('nights' => $nights, 'service' => $svc ? array('id' => (int) $svc['id'], 'name' => $svc['name'], 'rate' => (float) $svc['base_rate']) : null,
            'feeding_total' => self::money($feeding), 'medication_total' => self::money($meds));
    }

    private static function recordBoardingPayment(array $p)
    {
        $stay = self::requireStay(self::pick($p, array('stay_id')));
        if (!empty($stay['billing_id']) && Db::one('SELECT id FROM billing WHERE id = ?', array($stay['billing_id']))) {
            $bill = self::bill($stay['billing_id']);
            $due = (float) $bill['final_total'] - (float) $bill['amount_paid'];
            self::addPayment($bill['id'], min($due, max(0, (float) self::pick($p, array('amount')))), self::pick($p, array('payment_mode')));
            return array('success' => true, 'billing_id' => (int) $bill['id'], 'message' => 'Payment recorded');
        }
        $ch = self::stayCharges($stay);
        $lines = array();
        if ($ch['service']) {
            $lines[] = array('name' => $ch['service']['name'].' ('.$ch['nights'].' night'.($ch['nights'] === 1 ? '' : 's').')',
                'quantity' => 1, 'price' => self::money($ch['service']['rate'] * $ch['nights']), 'product_id' => null);
        }
        if ($ch['feeding_total'] > 0) {
            $lines[] = array('name' => 'Feeding', 'quantity' => 1, 'price' => $ch['feeding_total'], 'product_id' => null);
        }
        if ($ch['medication_total'] > 0) {
            $lines[] = array('name' => 'Medication', 'quantity' => 1, 'price' => $ch['medication_total'], 'product_id' => null);
        }
        $stayTotal = 0.0;
        foreach ($lines as $l) {
            $stayTotal += $l['price'];
        }
        $code = self::pick($p, array('coupon_code'));
        $coupon = $code ? self::coupon($code) : null;
        $couponAmt = self::couponAmount($coupon, $stayTotal);
        $pct = (float) self::pick($p, array('manual_discount_percent'));
        $fixed = (float) self::pick($p, array('manual_discount_fixed'));
        $manual = $pct > 0 ? round(max(0, $stayTotal - $couponAmt) * $pct / 100) : min(max(0, $stayTotal - $couponAmt), max(0, $fixed));
        $cart = isset($p['products_cart']) && is_array($p['products_cart']) ? $p['products_cart'] : array();
        foreach ($cart as $it) {
            $qty = (float) self::pick($it, array('cartQty', 'quantity'));
            if ($qty <= 0) {
                continue;
            }
            $pr = self::product(self::pick($it, array('id', 'product_id')));
            $lines[] = array('name' => $pr['name'], 'quantity' => $qty, 'price' => (float) $pr['price'], 'product_id' => $pr['id']);
        }
        $subtotal = 0.0;
        foreach ($lines as $l) {
            $subtotal += $l['quantity'] * $l['price'];
        }
        $final = self::money(max(0, $subtotal - $couponAmt - $manual));
        $amount = min($final, max(0, (float) self::pick($p, array('amount'))));
        $billId = self::transaction(function () use ($stay, $lines, $subtotal, $couponAmt, $manual, $final, $coupon, $amount, $p) {
            $client = Db::one('SELECT * FROM clients WHERE id = ?', array($stay['client_id']));
            $pet = Db::one('SELECT pet_name FROM pets WHERE id = ?', array($stay['pet_id']));
            $billId = self::createBill(array('bill_type' => 'BOARDING', 'boarding_stay_id' => $stay['id'], 'client_id' => $stay['client_id'],
                'customer_name' => $client ? $client['client_name'] : null, 'customer_phone' => $client ? $client['contact_number'] : null,
                'pet_name' => $pet ? $pet['pet_name'] : null, 'subtotal' => self::money($subtotal), 'coupon_discount' => $couponAmt,
                'manual_discount' => $manual, 'discount' => self::money($couponAmt + $manual), 'final_total' => $final,
                'coupon_code' => $coupon ? $coupon['code'] : null));
            foreach ($lines as $l) {
                if ($l['product_id']) {
                    self::takeStock($l['product_id'], $l['quantity']);
                }
                self::addItem($billId, $l['name'], $l['quantity'], $l['price'], $l['product_id'], $l['product_id'] ? 'product' : 'service');
            }
            self::addPayment($billId, $amount, self::pick($p, array('payment_mode')));
            self::useCoupon($coupon);
            $bill = self::bill($billId);
            Db::run('UPDATE boarding_stays SET billing_id = ?, amount_paid = ?, payment_mode = ? WHERE id = ?',
                array($billId, $bill['amount_paid'], self::pick($p, array('payment_mode')), $stay['id']));
            return $billId;
        });
        return array('success' => true, 'billing_id' => $billId, 'message' => 'Checkout complete');
    }

    // =================================================================== vendors

    /** Vendor sales in a period: shop and quick bills plus appointment products. */
    private static function vendorSales($vendorId, $start, $end)
    {
        list($start, $end) = array($start ?: '0000-01-01', ($end ?: '9999-12-31').' 23:59:59');
        $where = 'pr.vendor_id IS NOT NULL AND pr.clinic_id = ?'.($vendorId ? ' AND pr.vendor_id = ?' : '');
        $params = $vendorId ? array(self::$cid, $vendorId) : array(self::$cid);
        $rows = Db::all('SELECT pr.vendor_id, pr.id AS product_id, pr.name, pr.vendor_share_percentage, pr.vendor_clinic_fixed_per_unit,
                i.quantity, i.total, b.created_at AS sold_at
            FROM billing_items i JOIN billing b ON b.id = i.billing_id JOIN products pr ON pr.id = i.product_id
            WHERE '.$where.' AND b.created_at BETWEEN ? AND ?', array_merge($params, array($start, $end)));
        $rows = array_merge($rows, Db::all('SELECT pr.vendor_id, pr.id AS product_id, pr.name, pr.vendor_share_percentage, pr.vendor_clinic_fixed_per_unit,
                ap.quantity, ap.total, COALESCE(ap.created_at, a.appointment_date) AS sold_at
            FROM appointment_products ap JOIN appointments a ON a.id = ap.appointment_id JOIN products pr ON pr.id = ap.product_id
            WHERE '.$where.' AND ap.locked = 1 AND COALESCE(ap.created_at, a.appointment_date) BETWEEN ? AND ?', array_merge($params, array($start, $end))));
        $out = array();
        foreach ($rows as $r) {
            $gross = (float) $r['total'];
            $fixed = (float) $r['vendor_clinic_fixed_per_unit'];
            $clinic = $fixed > 0 ? min($gross, $fixed * (float) $r['quantity']) : $gross * (100 - (float) $r['vendor_share_percentage']) / 100;
            $r['gross'] = $gross;
            $r['clinic_amount'] = self::money($clinic);
            $r['vendor_owed'] = self::money($gross - $clinic);
            $out[] = $r;
        }
        return $out;
    }

    private static function consignmentSummary(array $p)
    {
        $by = array();
        $grand = array('gross_sales' => 0.0, 'clinic_amount' => 0.0, 'vendor_owed' => 0.0, 'units_sold' => 0.0);
        foreach (self::vendorSales(null, self::pick($p, array('startDate')), self::pick($p, array('endDate'))) as $r) {
            $v = (int) $r['vendor_id'];
            if (!isset($by[$v])) {
                $vendor = Db::one('SELECT vendor_name FROM vendors WHERE id = ?', array($v));
                $by[$v] = array('vendor_id' => $v, 'vendor_name' => $vendor ? $vendor['vendor_name'] : 'Vendor #'.$v,
                    'gross_sales' => 0.0, 'clinic_amount' => 0.0, 'vendor_owed' => 0.0, 'units_sold' => 0.0);
            }
            foreach (array('gross_sales' => 'gross', 'clinic_amount' => 'clinic_amount', 'vendor_owed' => 'vendor_owed', 'units_sold' => 'quantity') as $k => $src) {
                $by[$v][$k] = self::money($by[$v][$k] + (float) $r[$src]);
                $grand[$k] = self::money($grand[$k] + (float) $r[$src]);
            }
        }
        return array('success' => true, 'data' => array('vendors' => array_values($by), 'grandTotal' => $grand));
    }

    private static function settlementPreview(array $p)
    {
        $vendor = Rpc::requireRow('vendors', self::pick($p, array('vendorId', 'vendor_id')), self::$user);
        $start = self::pick($p, array('startDate'));
        $end = self::pick($p, array('endDate'));
        $sales = self::vendorSales($vendor['id'], $start, $end);
        $t = array('gross_sales' => 0.0, 'vendor_share' => 0.0, 'clinic_share' => 0.0, 'units_sold' => 0.0);
        foreach ($sales as $s) {
            $t['gross_sales'] += $s['gross'];
            $t['vendor_share'] += $s['vendor_owed'];
            $t['clinic_share'] += $s['clinic_amount'];
            $t['units_sold'] += (float) $s['quantity'];
        }
        foreach ($t as $k => $v) {
            $t[$k] = self::money($v);
        }
        $t['clinic_amount'] = $t['clinic_share'];
        $t['vendor_owed'] = $t['vendor_share'];
        return array('vendor' => $vendor, 'startDate' => $start, 'endDate' => $end, 'totals' => $t, 'items' => $sales);
    }

    private static function createSettlement(array $p)
    {
        $prev = self::settlementPreview($p);
        if (!$prev['startDate'] || !$prev['endDate']) {
            throw new RpcError('Pick the start and end of the period.');
        }
        Db::insert('vendor_settlements', array('clinic_id' => self::$cid, 'vendor_id' => $prev['vendor']['id'],
            'start_date' => substr($prev['startDate'], 0, 10), 'end_date' => substr($prev['endDate'], 0, 10),
            'gross_sales' => $prev['totals']['gross_sales'], 'vendor_share' => $prev['totals']['vendor_share'],
            'clinic_share' => $prev['totals']['clinic_share'], 'notes' => self::pick($p, array('notes'))));
        return array('success' => true, 'message' => 'Settlement recorded for '.$prev['vendor']['vendor_name']);
    }

    private static function settlements($vendorId)
    {
        if (is_array($vendorId)) {
            $vendorId = self::pick($vendorId, array('vendorId', 'vendor_id', 'id'));
        }
        $sql = 'SELECT s.*, v.vendor_name FROM vendor_settlements s LEFT JOIN vendors v ON v.id = s.vendor_id WHERE s.clinic_id = ?';
        $params = array(self::$cid);
        if ($vendorId) {
            $sql .= ' AND s.vendor_id = ?';
            $params[] = $vendorId;
        }
        $rows = Db::all($sql.' ORDER BY s.id DESC', $params);
        return array('success' => true, 'data' => $rows, 'settlements' => $rows, 'total' => count($rows));
    }

    private static function vendorTotals(array $rows)
    {
        foreach ($rows as &$r) {
            $r['recorded_settlements_vendor_share'] = (float) Db::one('SELECT COALESCE(SUM(vendor_share), 0) AS s FROM vendor_settlements WHERE vendor_id = ? AND clinic_id = ?',
                array($r['id'], self::$cid))['s'];
            $r['purchase_total'] = (float) Db::one('SELECT COALESCE(SUM(total_amount), 0) AS s FROM vendor_purchases WHERE vendor_id = ? AND clinic_id = ?',
                array($r['id'], self::$cid))['s'];
        }
        unset($r);
        return $rows;
    }

    private static function addVendorPurchase(array $p)
    {
        $vendor = Rpc::requireRow('vendors', self::pick($p, array('vendorId', 'vendor_id')), self::$user);
        $items = isset($p['items']) && is_array($p['items']) ? $p['items'] : array();
        $id = self::transaction(function () use ($vendor, $items, $p) {
            $total = 0.0;
            foreach ($items as $it) {
                $total += (float) self::pick($it, array('quantity')) * (float) self::pick($it, array('unitPrice', 'unit_price'));
            }
            $id = Db::insert('vendor_purchases', array('clinic_id' => self::$cid, 'vendor_id' => $vendor['id'],
                'purchase_date' => self::pick($p, array('purchaseDate', 'purchase_date')) ?: date('Y-m-d'),
                'payment_status' => self::pick($p, array('paymentStatus', 'payment_status')) ?: 'paid',
                'total_amount' => self::money($total), 'notes' => self::pick($p, array('notes'))));
            foreach ($items as $it) {
                $pid = self::pick($it, array('productId', 'product_id'));
                if ($pid) {
                    self::product($pid);
                }
                $q = (float) self::pick($it, array('quantity'));
                $u = (float) self::pick($it, array('unitPrice', 'unit_price'));
                Db::insert('vendor_purchase_items', array('clinic_id' => self::$cid, 'purchase_id' => $id, 'product_id' => $pid ?: null,
                    'item_name' => (string) self::pick($it, array('itemName', 'item_name')), 'quantity' => $q, 'unit_price' => $u,
                    'line_total' => self::money($q * $u)));
            }
            return $id;
        });
        return array('success' => true, 'id' => $id, 'message' => 'Purchase recorded');
    }

    // =================================================================== files, import and export

    private static function uploadedPath($name)
    {
        $path = self::localFile($name);
        if ($path === null) {
            throw new RpcError('No file was selected.');
        }
        return $path;
    }

    /** A file in the upload folder, by its base name only. */
    private static function localFile($name)
    {
        if (!is_string($name) || $name === '') {
            return null;
        }
        if (strpos($name, 'path=') !== false) {
            parse_str((string) parse_url($name, PHP_URL_QUERY), $q);
            $name = isset($q['path']) ? $q['path'] : $name;
        }
        $base = basename(str_replace('\\', '/', $name));
        $path = upload_dir().'/'.$base;
        return $base !== '' && $base[0] !== '.' && is_file($path) ? $path : null;
    }

    private static function saveFile($bytes, $ext)
    {
        $dir = upload_dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $name = 'pv-'.date('Ymd').'-'.bin2hex(random_bytes(8)).'.'.$ext;
        file_put_contents($dir.'/'.$name, $bytes);
        return $name;
    }

    private static function saveDataUrl($dataUrl)
    {
        if (!is_string($dataUrl) || !preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#i', $dataUrl, $m)) {
            throw new RpcError('Only PNG, JPG, WEBP or GIF images can be uploaded.');
        }
        $bytes = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
        if ($bytes === false || strlen($bytes) > 10 * 1024 * 1024) {
            throw new RpcError('The image could not be read or is larger than 10 MB.');
        }
        if (function_exists('getimagesizefromstring') && @getimagesizefromstring($bytes) === false) {
            throw new RpcError('That file is not a valid image.');
        }
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        return self::saveFile($bytes, $ext);
    }

    private static function dataUrl($path)
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = array('png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif');
        if (!isset($mime[$ext])) {
            throw new RpcError('Pick a PNG, JPG or WEBP image.');
        }
        return 'data:'.$mime[$ext].';base64,'.base64_encode((string) file_get_contents($path));
    }

    private static function scanProductsCsv($file)
    {
        $path = self::uploadedPath($file);
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'csv') {
            return array('success' => false, 'message' => 'This server reads CSV files. In Excel, use File > Save As > CSV, then import that file.');
        }
        $fh = fopen($path, 'r');
        $head = fgetcsv($fh);
        if (!$head) {
            fclose($fh);
            throw new RpcError('The file is empty.');
        }
        $head = array_map(function ($h) {
            return strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h)));
        }, $head);
        if (!in_array('name', $head, true)) {
            fclose($fh);
            throw new RpcError('The first row must name the columns: barcode_number, name, price, quantity, category.');
        }
        $rows = array();
        $n = 1;
        $existing = array();
        foreach (Db::all('SELECT name, barcode_number FROM products WHERE clinic_id = ?', array(self::$cid)) as $e) {
            $existing['n:'.strtolower($e['name'])] = true;
            if ($e['barcode_number'] !== null && $e['barcode_number'] !== '') {
                $existing['b:'.$e['barcode_number']] = true;
            }
        }
        while (($cells = fgetcsv($fh)) !== false) {
            $n++;
            if (count(array_filter($cells, 'strlen')) === 0) {
                continue;
            }
            $r = array();
            foreach ($head as $i => $h) {
                $r[$h] = isset($cells[$i]) ? trim($cells[$i]) : '';
            }
            $errors = array();
            $name = isset($r['name']) ? $r['name'] : '';
            if ($name === '') {
                $errors[] = 'Name is required';
            } elseif (isset($existing['n:'.strtolower($name)])) {
                $errors[] = 'A product with this name already exists';
            }
            $price = isset($r['price']) ? str_replace(',', '', $r['price']) : '';
            if ($price === '' || !is_numeric($price) || (float) $price < 0) {
                $errors[] = 'Price must be a number';
            }
            $qty = isset($r['quantity']) && $r['quantity'] !== '' ? str_replace(',', '', $r['quantity']) : '0';
            if (!is_numeric($qty) || (float) $qty < 0) {
                $errors[] = 'Quantity must be a number';
            }
            $barcode = isset($r['barcode_number']) ? $r['barcode_number'] : '';
            if ($barcode !== '' && isset($existing['b:'.$barcode])) {
                $errors[] = 'This barcode is already used';
            }
            $payload = array('barcode_number' => $barcode !== '' ? $barcode : null, 'name' => $name, 'price' => (float) $price,
                'quantity' => (float) $qty, 'category' => isset($r['category']) && $r['category'] !== '' ? $r['category'] : null);
            $rows[] = array('row' => $n, 'valid' => $errors === array(), 'payload' => $payload, 'errors' => $errors,
                'error' => implode('; ', $errors));
            if ($n > 5001) {
                break;
            }
        }
        fclose($fh);
        $valid = count(array_filter($rows, function ($r) { return $r['valid']; }));
        return array('success' => true, 'rows' => $rows, 'total' => count($rows), 'validCount' => $valid,
            'invalidCount' => count($rows) - $valid, 'fileName' => basename($path));
    }

    private static function confirmProductsImport(array $items)
    {
        $outcomes = array();
        $added = 0;
        foreach ($items as $it) {
            $row = isset($it['row']) ? $it['row'] : null;
            $data = Rpc::cleanData('products', isset($it['payload']) && is_array($it['payload']) ? $it['payload'] : array());
            if (empty($data['name'])) {
                $outcomes[] = array('row' => $row, 'success' => false, 'message' => 'Name is required');
                continue;
            }
            if (Db::one('SELECT id FROM products WHERE clinic_id = ? AND LOWER(name) = LOWER(?)', array(self::$cid, $data['name']))) {
                $outcomes[] = array('row' => $row, 'success' => false, 'message' => 'Already exists');
                continue;
            }
            unset($data['vendor_id']);
            $data['clinic_id'] = self::$cid;
            Db::insert('products', $data);
            $added++;
            $outcomes[] = array('row' => $row, 'success' => true);
        }
        return array('success' => true, 'added' => $added, 'skipped' => count($items) - $added, 'outcomes' => $outcomes);
    }

    const EXPORT_TABLES = array(
        'includeClients' => 'clients', 'includePets' => 'pets', 'includeAppointments' => 'appointments', 'includeEmployees' => 'employees',
    );

    private static function exportData(array $p)
    {
        Rpc::requirePrivileged(self::$user);
        $out = array('format' => 'podvet-export', 'version' => 1, 'exported_at' => date('c'), 'clinic' => self::clinicName());
        $any = false;
        foreach (self::EXPORT_TABLES as $flag => $table) {
            if (!empty($p[$flag])) {
                $any = true;
                $rows = Db::all('SELECT * FROM `'.$table.'` WHERE clinic_id = ? ORDER BY id', array(self::$cid));
                foreach ($rows as &$r) {
                    unset($r['clinic_id']);
                }
                unset($r);
                $out[$table] = $rows;
                if ($table === 'appointments') {
                    $svc = Db::all('SELECT * FROM appointment_services WHERE clinic_id = ? ORDER BY id', array(self::$cid));
                    foreach ($svc as &$s) {
                        unset($s['clinic_id']);
                    }
                    unset($s);
                    $out['appointment_services'] = $svc;
                }
            }
        }
        if (!$any) {
            throw new RpcError('Pick what to export.');
        }
        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $counts = array();
        foreach (self::EXPORT_TABLES as $t) {
            if (isset($out[$t])) {
                $counts[] = count($out[$t]).' '.$t;
            }
        }
        return array('success' => true, 'message' => 'Exported '.implode(', ', $counts).'.', 'base64' => base64_encode($json),
            'fileName' => 'podvet-export-'.date('Y-m-d').'.json', 'mimeType' => 'application/json');
    }

    /** Import a file made by Export: rows are added, ids are re-linked. */
    private static function importData($name)
    {
        Rpc::requirePrivileged(self::$user);
        $path = self::uploadedPath($name);
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'json') {
            return array('success' => false, 'message' => 'This server imports the .json file that Export makes. Excel files are not supported here.');
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || (isset($data['format']) && $data['format'] !== 'podvet-export')) {
            throw new RpcError('This file is not a PodVet export.');
        }
        $counts = self::transaction(function () use ($data) {
            $map = array('clients' => array(), 'pets' => array(), 'appointments' => array());
            $counts = array();
            $insert = function ($table, array $row, array $links) use (&$map) {
                $old = isset($row['id']) ? $row['id'] : null;
                $row = Rpc::cleanData($table, $row);
                foreach ($links as $col => $t) {
                    if (isset($row[$col])) {
                        if (!isset($map[$t][$row[$col]])) {
                            return false;
                        }
                        $row[$col] = $map[$t][$row[$col]];
                    }
                }
                $row['clinic_id'] = self::$cid;
                $new = Db::insert($table, $row);
                if ($old !== null && isset($map[$table])) {
                    $map[$table][$old] = $new;
                }
                return true;
            };
            $plan = array(
                'clients' => array(), 'pets' => array('client_id' => 'clients'), 'employees' => array(),
                'appointments' => array('pet_id' => 'pets', 'client_id' => 'clients'),
                'appointment_services' => array('appointment_id' => 'appointments'),
            );
            foreach ($plan as $table => $links) {
                if (!isset($data[$table]) || !is_array($data[$table])) {
                    continue;
                }
                $n = 0;
                foreach ($data[$table] as $row) {
                    if (is_array($row) && $insert($table, $row, $links)) {
                        $n++;
                    }
                }
                $counts[] = $n.' '.str_replace('_', ' ', $table);
            }
            return $counts;
        });
        return array('success' => true, 'message' => $counts ? 'Imported '.implode(', ', $counts).'.' : 'Nothing to import in that file.');
    }

    // =================================================================== records

    private static function recentVisit($petId)
    {
        if (is_array($petId)) {
            $petId = self::pick($petId, array('pet_id', 'petId', 'id'));
        }
        $pet = Rpc::requireRow('pets', $petId, self::$user);
        $sources = array(
            'soapNotes' => array('soap_notes', 'created_at'), 'vaccinations' => array('vaccinations', 'administered_on'),
            'dewormings' => array('dewormings', 'administered_on'), 'reports' => array('lab_reports', 'created_at'),
            'procedures' => array('procedures', 'performed_on'), 'bodyWeightRecords' => array('body_weight_records', 'recorded_on'),
            'labResults' => array('lab_test_results', 'test_date'),
        );
        $latest = null;
        foreach ($sources as $src) {
            if (!in_array($src[1], Db::columns($src[0]), true)) {
                continue;
            }
            $row = Db::one('SELECT MAX(substr('.$src[1].', 1, 10)) AS d FROM `'.$src[0].'` WHERE pet_id = ? AND clinic_id = ?', array($pet['id'], self::$cid));
            if ($row && $row['d'] && ($latest === null || $row['d'] > $latest)) {
                $latest = $row['d'];
            }
        }
        $data = array();
        foreach ($sources as $key => $src) {
            $data[$key] = $latest === null || !in_array($src[1], Db::columns($src[0]), true) ? array() : Db::all(
                'SELECT * FROM `'.$src[0].'` WHERE pet_id = ? AND clinic_id = ? AND substr('.$src[1].', 1, 10) = ? ORDER BY id',
                array($pet['id'], self::$cid, $latest));
        }
        return array('success' => true, 'latestDate' => $latest, 'data' => $data);
    }

    private static function setSoapTests(array $p)
    {
        $note = Rpc::requireRow('soap_notes', self::pick($p, array('soap_note_id')), self::$user);
        $names = isset($p['test_names']) && is_array($p['test_names']) ? $p['test_names'] : array();
        self::transaction(function () use ($note, $names) {
            Db::delete('pv_soap_tests', 'soap_note_id = :s AND clinic_id = :c', array('s' => $note['id'], 'c' => self::$cid));
            foreach (array_unique(array_filter(array_map('trim', array_map('strval', $names)))) as $n) {
                Db::insert('pv_soap_tests', array('clinic_id' => self::$cid, 'soap_note_id' => $note['id'], 'test_name' => $n));
            }
        });
        return array('success' => true);
    }

    // =================================================================== PDFs

    private static function header(Pdf $pdf, $title)
    {
        $s = Rpc::settingsRow(self::$cid) ?: array();
        $pdf->text(self::clinicName(), 16, true);
        $contact = trim(implode('  |  ', array_filter(array(isset($s['address']) ? $s['address'] : '', isset($s['phone']) ? $s['phone'] : ''))));
        if ($contact !== '') {
            $pdf->text($contact, 9);
        }
        $pdf->gap(4);
        $pdf->text($title, 13, true);
        $pdf->rule();
    }

    private static function rs($v)
    {
        return 'Rs '.number_format((float) $v, (float) $v == round((float) $v) ? 0 : 2);
    }

    private static function invoicePdf($title, $bill, array $customer, array $lines, $subtotal, $couponAmt, $manual, $final, $paid, $coupon)
    {
        $pdf = new Pdf();
        self::header($pdf, $title);
        $pdf->pairs(array_filter(array(
            'Date' => $bill ? substr($bill['created_at'], 0, 16) : date('Y-m-d H:i'),
            'Customer' => self::pick($customer, array('client_name', 'customer_name')) ?: 'Walk-in',
            'Phone' => self::pick($customer, array('contact_number', 'customer_phone')),
            'Pet' => self::pick($customer, array('pet_name')),
        )));
        $pdf->gap(6);
        $pdf->row(array(array('Item', 0.52), array('Qty', 0.12, 'right'), array('Price', 0.18, 'right'), array('Total', 0.18, 'right')), 9.5, true);
        $pdf->rule();
        foreach ($lines as $l) {
            $pdf->row(array(array($l['name'], 0.52), array(self::qty($l['quantity']), 0.12, 'right'),
                array(self::rs($l['price']), 0.18, 'right'), array(self::rs(isset($l['total']) ? $l['total'] : $l['quantity'] * $l['price']), 0.18, 'right')));
        }
        $pdf->rule();
        $tot = array(array('Subtotal', $subtotal));
        if ($couponAmt > 0) {
            $tot[] = array('Coupon'.($coupon ? ' ('.$coupon.')' : ''), -$couponAmt);
        }
        if ($manual > 0) {
            $tot[] = array('Discount', -$manual);
        }
        $tot[] = array('Total', $final);
        if ($bill !== null) {
            $tot[] = array('Paid', $paid);
            if ($final - $paid > 0.004) {
                $tot[] = array('Balance due', $final - $paid);
            }
        }
        foreach ($tot as $t) {
            $pdf->row(array(array('', 0.5), array($t[0], 0.3, 'right'), array(($t[1] < 0 ? '- ' : '').self::rs(abs($t[1])), 0.2, 'right')), 10, $t[0] === 'Total');
        }
        $pdf->gap(14);
        $pdf->text('Thank you for trusting us with your pet.', 9, false, 'center');
        return $pdf->output();
    }

    private static function appointmentInvoicePdf(array $appt, array $calc)
    {
        $client = Db::one('SELECT * FROM clients WHERE id = ?', array($appt['client_id'])) ?: array();
        $pet = Db::one('SELECT pet_name FROM pets WHERE id = ?', array($appt['pet_id'])) ?: array();
        $bill = $calc['bill'] ?: array('created_at' => self::now(), 'invoice_no' => '', 'coupon_code' => null);
        $bytes = self::invoicePdf('Invoice '.$bill['invoice_no'], $bill, $client + $pet, $calc['lines'], $calc['gross'],
            $calc['coupon_discount'], $calc['manual_discount'], $calc['final'], $calc['paid'], $bill['coupon_code']);
        return self::saveFile($bytes, 'pdf');
    }

    private static function unpaidLedger(array $client)
    {
        $c = Rpc::requireRow('clients', self::pick($client, array('client_id', 'id')), self::$user);
        $pdf = new Pdf();
        self::header($pdf, 'Outstanding balance');
        $pdf->pairs(array('Client' => $c['client_name'], 'Phone' => (string) $c['contact_number'], 'Date' => date('Y-m-d')));
        $pdf->gap(6);
        $pdf->row(array(array('Date', 0.16), array('Details', 0.48), array('Billed', 0.12, 'right'), array('Paid', 0.12, 'right'), array('Due', 0.12, 'right')), 9.5, true);
        $pdf->rule();
        $total = 0.0;
        foreach (self::owedAppointments($c['id']) as $pair) {
            list($a, $calc) = $pair;
            $names = array_map(function ($l) { return $l['name']; }, $calc['lines']);
            $pdf->row(array(array($a['appointment_date'], 0.16), array('Appointment: '.implode(', ', $names), 0.48),
                array(self::rs($calc['final']), 0.12, 'right'), array(self::rs($calc['paid']), 0.12, 'right'), array(self::rs($calc['remaining']), 0.12, 'right')));
            $total += $calc['remaining'];
        }
        foreach (array('QUICK' => 'Quick bill', 'POS' => 'Shop sale') as $type => $label) {
            foreach (self::owedBills($type, $c['id']) as $b) {
                $due = (float) $b['final_total'] - (float) $b['amount_paid'];
                $pdf->row(array(array(substr($b['created_at'], 0, 10), 0.16), array($label.' '.$b['invoice_no'], 0.48),
                    array(self::rs($b['final_total']), 0.12, 'right'), array(self::rs($b['amount_paid']), 0.12, 'right'), array(self::rs($due), 0.12, 'right')));
                $total += $due;
            }
        }
        $pdf->rule();
        $pdf->row(array(array('Total outstanding', 0.76, 'right'), array(self::rs($total), 0.24, 'right')), 11, true);
        $bytes = $pdf->output();
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($bytes)), 'pdfPath' => self::saveFile($bytes, 'pdf'));
    }

    private static function posSlip(array $p)
    {
        $lines = array();
        $cart = isset($p['cart']) && is_array($p['cart']) ? $p['cart'] : array();
        foreach ($cart as $it) {
            $q = (float) self::pick($it, array('cartQty', 'quantity'));
            $lines[] = array('name' => (string) self::pick($it, array('name')), 'quantity' => $q, 'price' => (float) self::pick($it, array('price')),
                'total' => (float) (self::pick($it, array('total')) ?: $q * (float) self::pick($it, array('price'))));
        }
        $customer = isset($p['customer']) && is_array($p['customer']) ? $p['customer'] : array();
        $coupon = isset($p['coupon']) && is_array($p['coupon']) ? self::pick($p['coupon'], array('code')) : self::pick($p, array('coupon'));
        $bytes = self::invoicePdf('Receipt '.self::pick($p, array('invoice_no')), null, $customer, $lines, (float) self::pick($p, array('subtotal')),
            (float) self::pick($p, array('discount')), (float) self::pick($p, array('manualDiscountAmount')), (float) self::pick($p, array('finalTotal')), 0, $coupon);
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($bytes)), 'message' => 'Slip opened for printing');
    }

    private static function stayInvoice(array $p, $save)
    {
        $stay = self::requireStay(self::pick($p, array('stay_id')));
        $client = Db::one('SELECT * FROM clients WHERE id = ?', array($stay['client_id'])) ?: array();
        $pet = Db::one('SELECT pet_name FROM pets WHERE id = ?', array($stay['pet_id'])) ?: array();
        $lines = array();
        $cart = isset($p['cart']) && is_array($p['cart']) ? $p['cart'] : array();
        foreach ($cart as $it) {
            $q = (float) self::pick($it, array('quantity', 'cartQty'));
            $pr = (float) self::pick($it, array('price'));
            $lines[] = array('name' => (string) self::pick($it, array('name')), 'quantity' => $q, 'price' => $pr, 'total' => $q * $pr);
        }
        $bill = !empty($stay['billing_id']) ? Db::one('SELECT * FROM billing WHERE id = ?', array($stay['billing_id'])) : null;
        $discount = (float) self::pick($p, array('discount'));
        $bytes = self::invoicePdf('Boarding invoice', $bill, $client + $pet, $lines, (float) self::pick($p, array('subtotal')), 0, $discount,
            (float) self::pick($p, array('final_total')), $bill ? (float) $bill['amount_paid'] : 0, null);
        $out = array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($bytes)));
        if ($save) {
            $out['pdfPath'] = self::saveFile($bytes, 'pdf');
        }
        return $out;
    }

    private static function stayHeader(Pdf $pdf, array $stay)
    {
        $stay = self::stays('s.id = '.(int) $stay['id'])[0];
        $pet = Db::one('SELECT * FROM pets WHERE id = ?', array($stay['pet_id'])) ?: array();
        $pdf->pairs(array_filter(array(
            'Pet' => isset($pet['pet_name']) ? $pet['pet_name'] : '', 'Species' => trim((isset($pet['species']) ? $pet['species'] : '').' '.(isset($pet['breed']) ? $pet['breed'] : '')),
            'Owner' => isset($stay['client_name']) ? $stay['client_name'] : '', 'Phone' => isset($stay['contact_number']) ? $stay['contact_number'] : '',
            'Checked in' => substr((string) $stay['date_in'], 0, 16), 'Cage' => (string) $stay['cage_label'],
            'Expected check-out' => substr((string) $stay['expected_checkout_date'], 0, 10), 'Checked out' => substr((string) $stay['date_out'], 0, 16),
        )));
        return $stay;
    }

    private static function consentForm($stayId)
    {
        $stay = self::requireStay($stayId);
        $pdf = new Pdf();
        self::header($pdf, 'Boarding consent form');
        self::stayHeader($pdf, $stay);
        $pdf->gap(8);
        if (!empty($stay['purpose'])) {
            $pdf->text('Purpose: '.$stay['purpose'], 10);
        }
        $pdf->text('Needs vaccination: '.((int) $stay['needs_vaccination'] ? 'Yes' : 'No').'    Needs deworming: '.((int) $stay['needs_deworming'] ? 'Yes' : 'No')
            .'    Owner provides food: '.((int) $stay['owner_provides_food'] ? 'Yes' : 'No'), 10);
        if (!empty($stay['notes'])) {
            $pdf->text('Notes: '.$stay['notes'], 10);
        }
        $pdf->gap(10);
        $pdf->text('I, the owner of the pet named above, agree to leave my pet in the care of '.self::clinicName()
            .'. I confirm the information given is correct. I authorise the clinic to give routine care, feeding and any emergency treatment '
            .'the attending veterinarian considers necessary, and I agree to pay the charges for the stay and any treatment given.', 10);
        $pdf->gap(36);
        $pdf->row(array(array('Owner signature: ______________________', 0.5), array('Date: ________________', 0.5)), 10);
        $pdf->gap(20);
        $pdf->row(array(array('Received by: __________________________', 0.5), array('Clinic stamp', 0.5)), 10);
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($pdf->output())));
    }

    private static function dailySummary(array $p)
    {
        $stay = self::requireStay(self::pick($p, array('stay_id')));
        $from = substr((string) (self::pick($p, array('date_from')) ?: date('Y-m-d')), 0, 10);
        $to = substr((string) (self::pick($p, array('date_to')) ?: $from), 0, 10);
        $pdf = new Pdf();
        self::header($pdf, 'Daily summary '.($from === $to ? $from : $from.' to '.$to));
        self::stayHeader($pdf, $stay);
        self::careSection($pdf, $stay, $from, $to.' 23:59:59');
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($pdf->output())));
    }

    private static function hospitalizationSummary($stayId)
    {
        $stay = self::requireStay($stayId);
        $pdf = new Pdf();
        self::header($pdf, 'Hospitalization summary');
        self::stayHeader($pdf, $stay);
        if (!empty($stay['hospitalization_purpose']) || !empty($stay['purpose'])) {
            $pdf->gap(4);
            $pdf->text('Reason: '.($stay['hospitalization_purpose'] ?: $stay['purpose']), 10);
        }
        $meds = Db::all('SELECT * FROM boarding_medications WHERE stay_id = ? AND clinic_id = ? ORDER BY id', array($stay['id'], self::$cid));
        if ($meds) {
            $pdf->gap(8);
            $pdf->text('Medications', 11, true);
            foreach ($meds as $m) {
                $pdf->text('- '.$m['drug_name'].($m['dose'] ? ', '.$m['dose'] : '').($m['interval_minutes'] ? ', every '.round($m['interval_minutes'] / 60, 1).' h' : '')
                    .((int) $m['is_active'] ? '' : ' (stopped '.substr((string) $m['discontinued_at'], 0, 10).')'), 9.5);
            }
        }
        self::careSection($pdf, $stay, '0000-01-01', '9999-12-31');
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($pdf->output())));
    }

    private static function careSection(Pdf $pdf, array $stay, $from, $to)
    {
        $vitals = Db::all('SELECT * FROM soap_notes WHERE boarding_stay_id = ? AND clinic_id = ? AND created_at BETWEEN ? AND ? ORDER BY id',
            array($stay['id'], self::$cid, $from, $to));
        $pdf->gap(8);
        $pdf->text('Vitals', 11, true);
        if (!$vitals) {
            $pdf->text('No vitals recorded.', 9.5);
        }
        foreach ($vitals as $v) {
            $parts = array();
            foreach (array('temperature' => 'Temp', 'heart_rate' => 'HR', 'respiratory_rate' => 'RR', 'weight' => 'Weight', 'mucous_membrane' => 'MM',
                'hydration_status' => 'Hydration', 'mentation' => 'Mentation') as $k => $l) {
                if (isset($v[$k]) && $v[$k] !== null && $v[$k] !== '') {
                    $parts[] = $l.' '.$v[$k];
                }
            }
            $pdf->text(substr((string) $v['created_at'], 0, 16).': '.($parts ? implode(', ', $parts) : 'check recorded').($v['doctor_notes'] ? ' - '.$v['doctor_notes'] : ''), 9.5);
        }
        $log = Db::all('SELECT * FROM boarding_care_log WHERE stay_id = ? AND clinic_id = ? AND created_at BETWEEN ? AND ? ORDER BY id',
            array($stay['id'], self::$cid, $from, $to));
        $pdf->gap(8);
        $pdf->text('Feeding and medication', 11, true);
        if (!$log) {
            $pdf->text('Nothing logged.', 9.5);
        }
        foreach ($log as $l) {
            $pdf->text(substr((string) $l['created_at'], 0, 16).': '.ucfirst(strtolower((string) $l['log_type'])).' - '
                .($l['display_name'] ?: $l['item_name']).((float) $l['quantity'] > 0 ? ' x '.self::qty($l['quantity']) : '')
                .($l['logged_by'] ? ' (by '.$l['logged_by'].')' : '').($l['notes'] ? ' - '.$l['notes'] : ''), 9.5);
        }
    }

    private static function prescriptionPdf(array $p)
    {
        $rx = isset($p['prescription']) && is_array($p['prescription']) ? $p['prescription'] : array();
        $pet = isset($p['pet']) && is_array($p['pet']) ? $p['pet'] : array();
        $pdf = new Pdf();
        self::header($pdf, 'Prescription');
        $pdf->pairs(array_filter(array('Pet' => self::pick($pet, array('pet_name')), 'Species' => self::pick($pet, array('species')),
            'Owner' => self::pick($pet, array('client_name')), 'Date' => substr((string) self::pick($rx, array('prescribed_on')), 0, 10),
            'Prescribed by' => self::pick($rx, array('prescribed_by')))));
        $pdf->gap(8);
        $meds = isset($rx['medications']) && is_array($rx['medications']) ? $rx['medications'] : array();
        if (!$meds && !empty($rx['id'])) {
            $meds = Db::all('SELECT * FROM prescription_medications WHERE prescription_id = ? AND clinic_id = ?', array($rx['id'], self::$cid));
        }
        $pdf->row(array(array('Medicine', 0.34), array('Dosage', 0.22), array('Frequency', 0.22), array('Duration', 0.22)), 9.5, true);
        $pdf->rule();
        foreach ($meds as $m) {
            $pdf->row(array(array((string) self::pick($m, array('name')), 0.34), array((string) self::pick($m, array('dosage')), 0.22),
                array((string) self::pick($m, array('frequency')), 0.22), array((string) self::pick($m, array('duration')), 0.22)));
        }
        if (!empty($rx['notes'])) {
            $pdf->gap(8);
            $pdf->text('Notes: '.$rx['notes'], 10);
        }
        $pdf->gap(40);
        $pdf->text('Signature: ______________________', 10, false, 'right');
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($pdf->output())));
    }

    private static function labSlip(array $p)
    {
        $pet = isset($p['pet']) && is_array($p['pet']) ? $p['pet'] : array();
        $pdf = new Pdf();
        self::header($pdf, 'Lab request');
        $pdf->pairs(array_filter(array('Client' => self::pick($p, array('client_name')), 'Phone' => self::pick($p, array('contact_number')),
            'Pet' => self::pick($pet, array('pet_name')), 'Species' => self::pick($pet, array('species')), 'Sex' => self::pick($pet, array('sex')),
            'Breed' => self::pick($pet, array('breed')), 'Age' => self::pick($pet, array('age')), 'Date' => date('Y-m-d'))));
        $pdf->gap(8);
        $pdf->text('Tests requested', 11, true);
        $pdf->text((string) self::pick($p, array('tests')), 10);
        $pdf->gap(10);
        $pdf->text('Ordered by: '.self::pick($p, array('ordered_by')), 10);
        return array('success' => true, 'data' => array('__pdfBuffer' => base64_encode($pdf->output())));
    }

    private static function expensePdf(array $p)
    {
        $from = substr((string) (self::pick($p, array('date', 'startDate')) ?: date('Y-m-d')), 0, 10);
        $to = substr((string) (self::pick($p, array('date', 'endDate')) ?: $from), 0, 10);
        $rows = Db::all('SELECT e.*, ec.name AS category_name FROM expenses e LEFT JOIN expense_categories ec ON ec.id = e.category_id
            WHERE e.clinic_id = ? AND substr(COALESCE(e.date, e.created_at), 1, 10) BETWEEN ? AND ? ORDER BY COALESCE(e.date, e.created_at), e.id',
            array(self::$cid, $from, $to));
        $pdf = new Pdf();
        self::header($pdf, 'Expenses '.($from === $to ? $from : $from.' to '.$to));
        $pdf->row(array(array('Date', 0.15), array('Expense', 0.35), array('Category', 0.2), array('Notes', 0.15), array('Amount', 0.15, 'right')), 9.5, true);
        $pdf->rule();
        $total = 0.0;
        foreach ($rows as $r) {
            $pdf->row(array(array(substr((string) ($r['date'] ?: $r['created_at']), 0, 10), 0.15), array($r['name'], 0.35),
                array((string) $r['category_name'], 0.2), array((string) $r['notes'], 0.15), array(self::rs($r['amount']), 0.15, 'right')));
            $total += (float) $r['amount'];
        }
        $pdf->rule();
        $pdf->row(array(array('Total', 0.85, 'right'), array(self::rs($total), 0.15, 'right')), 10.5, true);
        return array('success' => true, 'message' => 'Expense report downloaded.', 'fileName' => 'expenses-'.$from.($to !== $from ? '-to-'.$to : '').'.pdf',
            'data' => array('__pdfBuffer' => base64_encode($pdf->output())));
    }

    // =================================================================== AI helpers

    /**
     * One request to the Claude Messages API. The server's PHP 7.0 cannot run
     * the official PHP SDK, so this is a plain HTTPS call. The key lives in
     * config.php as 'anthropic_api_key'.
     */
    private static function claude(array $content, $system, $maxTokens = 1500)
    {
        $c = require dirname(__DIR__).'/config.php';
        $key = isset($c['anthropic_api_key']) ? trim((string) $c['anthropic_api_key']) : '';
        if ($key === '') {
            throw new RpcError('AI help is not set up on this server. Add an Anthropic API key to config.php to turn it on.');
        }
        $body = json_encode(array(
            'model' => isset($c['anthropic_model']) && $c['anthropic_model'] ? $c['anthropic_model'] : 'claude-opus-5-5',
            'max_tokens' => $maxTokens,
            'output_config' => array('effort' => 'low'),
            'fallbacks' => 'default',
            'system' => $system,
            'messages' => array(array('role' => 'user', 'content' => $content)),
        ));
        $headers = array('content-type: application/json', 'x-api-key: '.$key, 'anthropic-version: 2023-06-01',
            'anthropic-beta: server-side-fallback-2026-07-01');
        if (function_exists('curl_init')) {
            $ch = curl_init('https://api.anthropic.com/v1/messages');
            curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 10));
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } else {
            $raw = @file_get_contents('https://api.anthropic.com/v1/messages', false, stream_context_create(array('http' => array(
                'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 90, 'ignore_errors' => true))));
            $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
        }
        $res = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($res)) {
            error_log('PodVet AI: HTTP '.$status.' '.substr((string) $raw, 0, 300));
            throw new RpcError($status === 401 ? 'The Anthropic API key in config.php was not accepted.' : 'The AI service could not be reached. Please try again.');
        }
        if (isset($res['stop_reason']) && $res['stop_reason'] === 'refusal') {
            throw new RpcError('The AI declined this request.');
        }
        $text = '';
        foreach (isset($res['content']) ? $res['content'] : array() as $block) {
            if (isset($block['type']) && $block['type'] === 'text') {
                $text .= $block['text'];
            }
        }
        return trim($text);
    }

    private static function refineSoap(array $p)
    {
        $text = trim((string) self::pick($p, array('text')));
        if ($text === '') {
            throw new RpcError('Type something first.');
        }
        $ctx = '';
        if (isset($p['context']) && is_array($p['context'])) {
            foreach ($p['context'] as $k => $v) {
                $ctx .= $k.': '.(is_scalar($v) ? $v : json_encode($v))."\n";
            }
        }
        $out = self::claude(array(array('type' => 'text', 'text' =>
            "Field: ".self::pick($p, array('fieldLabel'))."\n".($ctx !== '' ? "Other fields of this note, for context only:\n".$ctx."\n" : '')
            ."Text to rewrite:\n".$text)),
            'You tidy up the wording of veterinary SOAP notes. Rewrite the given text as clear, concise clinical language a vet would write. '
            .'Keep every fact, number and drug name; never add findings, diagnoses or treatments that are not in the text. '
            .'Reply with the rewritten text only, no preamble.');
        return array('success' => true, 'data' => array('refined' => $out));
    }

    private static function refineReminder(array $p)
    {
        $text = trim((string) self::pick($p, array('text')));
        if ($text === '') {
            throw new RpcError('Type something first.');
        }
        $out = self::claude(array(array('type' => 'text', 'text' => $text)),
            'You rewrite short reminder notes that a vet clinic sends to pet owners. Make the note friendly, clear and brief (one or two sentences). '
            .'Keep every date, name and instruction. Reply with the note only.', 400);
        return array('success' => true, 'data' => array('refined' => $out));
    }

    private static function scanProductImage(array $p)
    {
        $img = (string) self::pick($p, array('imageBase64'));
        if ($img === '' || base64_decode($img, true) === false) {
            throw new RpcError('Upload a photo of the product first.');
        }
        $bytes = base64_decode($img);
        $mime = 'image/jpeg';
        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($bytes);
            if ($info === false) {
                throw new RpcError('That file is not an image.');
            }
            $mime = $info['mime'];
        }
        $out = self::claude(array(
            array('type' => 'image', 'source' => array('type' => 'base64', 'media_type' => $mime, 'data' => $img)),
            array('type' => 'text', 'text' => 'Read this veterinary product packaging. Reply with JSON only: '
                .'{"name": string, "category": string or null, "price": number or null, "barcode_number": string or null, "description": string or null}. '
                .'Use null for anything you cannot read. Do not guess a price that is not printed.'),
        ), 'You extract product details from photos for a vet clinic inventory. Reply with a single JSON object and nothing else.', 800);
        if (preg_match('/\{.*\}/s', $out, $m)) {
            $out = $m[0];
        }
        $data = json_decode($out, true);
        if (!is_array($data) || empty($data['name'])) {
            throw new RpcError('Could not read the product details from that photo.');
        }
        return array('success' => true, 'data' => $data);
    }
}
